<?php

namespace App\Support;

use App\Enums\AssetType;
use App\Models\InvestmentAsset;
use App\Models\InvestmentQuote;
use Illuminate\Support\Facades\Log;

/**
 * Atualiza as cotações guardadas no banco, só dos tickers que alguém com Premium tem na carteira
 * (quem perdeu o Premium não gasta a cota da brapi). Para caber no plano grátis:
 * - B3 (ações, FIIs, ETFs, BDRs, IVVB11...): catálogo público da brapi, sem token e sem gastar cota;
 * - cripto: todas as moedas numa consulta só;
 * - Stocks e ETFs no exterior (em US$): 1 consulta por ticker (ou por grupo, se o plano deixar).
 * A renda fixa não tem cotação (é calculada na curva).
 */
class QuoteUpdater
{
    /** Até quantos tickers da B3 vale buscar um a um (acima disso, baixa o catálogo inteiro). */
    public const SEARCH_LIMIT = 3;

    /**
     * @param  array<int, string>|null  $tickers  Nulo = tickers em uso por quem tem Investimentos (Premium).
     * @return int Quantos tickers foram atualizados.
     */
    public static function run(?array $tickers = null): int
    {
        $assets = InvestmentAsset::query()
            ->whereIn('user_id', PlanLimits::investmentUsers()->select('id'))
            ->where('type', '!=', AssetType::FixedIncome->value)
            ->when($tickers !== null, fn ($q) => $q->whereIn('ticker', array_map('strtoupper', $tickers)))
            ->get(['ticker', 'type', 'currency'])
            ->unique('ticker');

        // Pedido de um ticker que ainda não está em carteira nenhuma (ex.: formulário): pela cara do código.
        foreach (array_diff(array_map('strtoupper', $tickers ?? []), $assets->pluck('ticker')->all()) as $ticker) {
            $type = AssetType::guess($ticker);
            $assets->push(new InvestmentAsset(['ticker' => $ticker, 'type' => $type, 'currency' => $type->currencyFor($ticker)]));
        }

        if ($assets->isEmpty()) {
            return 0;
        }

        $quotes = [];
        $b3 = $assets->filter(fn ($a) => $a->type !== AssetType::Crypto && $a->currency === 'BRL')->pluck('ticker')->values()->all();
        $crypto = $assets->filter(fn ($a) => $a->type === AssetType::Crypto)->pluck('ticker')->values()->all();
        $usd = $assets->filter(fn ($a) => $a->currency === 'USD')->pluck('ticker')->values()->all();

        if ($b3 !== []) {
            $quotes += self::fromCatalog($b3);
        }

        if ($crypto !== [] && Brapi::hasToken()) {
            $quotes += Brapi::cryptoQuotes($crypto);
        }

        if ($usd !== [] && Brapi::hasToken()) {
            $quotes += Brapi::quotes($usd);
        }

        foreach ($quotes as $ticker => $quote) {
            $day = ($quote['market_time'] ?? now())->toDateString();

            InvestmentQuote::updateOrCreate(
                ['ticker' => $ticker, 'quoted_on' => $day],
                ['price' => $quote['price'], 'change_pct' => $quote['change'] ?? null, 'market_time' => $quote['market_time']],
            );

            if ($quote['name']) {
                InvestmentAsset::where('ticker', $ticker)->whereNull('name')->update(['name' => mb_substr($quote['name'], 0, 120)]);
            }
        }

        return count($quotes);
    }

    /**
     * Cotações da B3 pelo catálogo público (sem token). Poucos tickers: busca um a um; muitos: o catálogo inteiro.
     *
     * @param  array<int, string>  $tickers
     * @return array<string, array{price: int, change: float|null, name: string|null, market_time: null}>
     */
    private static function fromCatalog(array $tickers): array
    {
        if (count($tickers) <= self::SEARCH_LIMIT) {
            $found = array_filter(array_map(fn ($t) => Brapi::lastQuote($t), $tickers));
        } else {
            try {
                $found = Brapi::freshTickers();
            } catch (\Throwable $e) {
                Log::warning('brapi: falha ao baixar o catálogo para as cotações', ['erro' => $e->getMessage()]);

                return [];
            }
        }

        return collect($found)
            ->filter(fn ($t) => in_array($t['symbol'], $tickers, true) && $t['price'])
            ->mapWithKeys(fn ($t) => [$t['symbol'] => ['price' => $t['price'], 'change' => $t['change'] ?? null, 'name' => $t['name'], 'market_time' => null]])
            ->all();
    }
}
