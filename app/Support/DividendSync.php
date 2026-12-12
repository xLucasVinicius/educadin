<?php

namespace App\Support;

use App\Enums\AssetType;
use App\Enums\DividendKind;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Lança os proventos automaticamente a partir da brapi: cotas na data com × valor por cota.
 * JCP entra líquido de 15% de IR. Proventos editados ou excluídos pela pessoa são respeitados.
 */
class DividendSync
{
    /** Imposto retido na fonte sobre JCP. */
    public const JCP_TAX = 0.15;

    /**
     * Só os ativos de quem tem Investimentos (Premium); os dados dos outros ficam como estão.
     *
     * @param  array<int, string>|null  $tickers  Nulo = todos os tickers em uso.
     * @return int Quantos eventos de provento vieram da brapi.
     */
    public static function run(?array $tickers = null): int
    {
        $assets = InvestmentAsset::query()
            ->whereIn('user_id', PlanLimits::investmentUsers()->select('id'))
            ->when($tickers !== null, fn ($q) => $q->whereIn('ticker', array_map('strtoupper', $tickers)))
            // Só ações e FIIs têm proventos automáticos (ETFs, BDRs e o resto: lançamento manual).
            ->whereIn('type', array_map(fn (AssetType $t) => $t->value, array_filter(AssetType::cases(), fn (AssetType $t) => $t->hasAutoDividends())))
            ->with('trades')
            ->get()
            ->groupBy('ticker');

        $events = 0;

        foreach ($assets as $ticker => $group) {
            $fii = $group->first()->type === AssetType::Fii;

            try {
                $list = Brapi::dividends($ticker, $fii);
            } catch (\Throwable $e) {
                Log::warning('brapi: falha ao buscar proventos', ['ticker' => $ticker, 'erro' => $e->getMessage()]);

                continue;
            }

            $events += count($list);

            foreach ($group as $asset) {
                self::syncAsset($asset, $list);
            }
        }

        return $events;
    }

    /**
     * @param  array<int, array{kind: string, label: string, rate: float, record_date: string, payment_date: string}>  $events
     */
    public static function syncAsset(InvestmentAsset $asset, array $events): void
    {
        /** @var Collection<string, InvestmentDividend> $existing */
        $existing = InvestmentDividend::query()
            ->where('investment_asset_id', $asset->id)
            ->where('source', InvestmentDividend::SOURCE_BRAPI)
            ->get()
            ->keyBy('external_key');

        foreach ($events as $event) {
            $key = self::key($event);
            $current = $existing->get($key);

            // O que a pessoa editou ou excluiu fica como ela deixou.
            if ($current && ($current->edited_at || $current->dismissed_at)) {
                continue;
            }

            $quantity = Portfolio::replay($asset->trades, CarbonImmutable::parse($event['record_date'])->endOfDay())['quantity'];
            $amount = self::amount($quantity, $event['rate'], $event['kind']);

            if ($amount <= 0) {
                $current?->delete();

                continue;
            }

            $data = [
                'kind' => DividendKind::from($event['kind']),
                'amount' => $amount,
                'per_share' => $event['rate'],
                'quantity' => $quantity,
                'record_date' => $event['record_date'],
                'paid_on' => $event['payment_date'],
            ];

            if ($current) {
                $current->update($data);
            } else {
                // Guardado na lista para um evento repetido na resposta não duplicar.
                $existing[$key] = InvestmentDividend::create([
                    ...$data,
                    'user_id' => $asset->user_id,
                    'investment_asset_id' => $asset->id,
                    'source' => InvestmentDividend::SOURCE_BRAPI,
                    'external_key' => $key,
                ]);
            }
        }
    }

    /** Valor em centavos; JCP já líquido do IR. */
    public static function amount(int|float $quantity, float $rate, string $kind): int
    {
        $gross = $quantity * $rate * 100;

        return (int) round($kind === 'jcp' ? $gross * (1 - self::JCP_TAX) : $gross);
    }

    /** Chave estável do evento: tipo|data com|data de pagamento|valor por cota. */
    public static function key(array $event): string
    {
        return implode('|', [$event['kind'], $event['record_date'], $event['payment_date'], rtrim(rtrim(number_format($event['rate'], 8, '.', ''), '0'), '.')]);
    }
}
