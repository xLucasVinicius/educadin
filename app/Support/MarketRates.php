<?php

namespace App\Support;

use App\Models\InvestmentAsset;
use App\Models\InvestmentRate;
use App\Models\InvestmentTrade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Dólar, Selic e IPCA guardados por dia (tabela investment_rates), iguais para todos.
 * A sincronização roda 1 vez por dia útil e gasta 3 consultas da brapi no total.
 * Num dia sem valor guardado vale o último conhecido.
 */
class MarketRates
{
    public const SELIC = 'selic';

    public const IPCA = 'ipca';

    public const USD = 'usd';

    /** Valores de reserva quando a série ainda não foi baixada. */
    public const FALLBACK = [self::SELIC => 13.75, self::IPCA => 4.5, self::USD => 5.5];

    /**
     * Séries já lidas do banco nesta requisição (série => [Y-m-d => valor]). Fica no container
     * (escopo da requisição/job), para não vazar entre requisições, jobs e testes.
     */
    private static function loaded(): \ArrayObject
    {
        if (! app()->bound('investments.market-rates')) {
            app()->scoped('investments.market-rates', fn () => new \ArrayObject);
        }

        return app('investments.market-rates');
    }

    /** Esquece o que foi lido do banco (depois de gravar novos valores). */
    public static function flush(): void
    {
        self::loaded()->exchangeArray([]);
    }

    /** Valor da série no dia (o último conhecido até ali; antes do primeiro, o primeiro). */
    public static function at(string $series, CarbonImmutable|string|null $date = null): float
    {
        $values = self::series($series);
        $day = ($date === null ? CarbonImmutable::today() : CarbonImmutable::parse($date))->toDateString();

        if ($values === []) {
            return self::FALLBACK[$series];
        }

        $found = null;

        foreach ($values as $on => $value) {
            if ($on > $day) {
                break;
            }

            $found = $value;
        }

        return $found ?? reset($values);
    }

    /** Há valor guardado para a série? */
    public static function has(string $series): bool
    {
        return self::series($series) !== [];
    }

    /** Dólar (R$ por US$) no dia. */
    public static function usd(CarbonImmutable|string|null $date = null): float
    {
        return self::at(self::USD, $date);
    }

    /** Variação do dólar no último dia guardado, em %. */
    public static function usdChange(): ?float
    {
        $values = array_values(self::series(self::USD));
        $count = count($values);

        return $count >= 2 && $values[$count - 2] > 0 ? round(($values[$count - 1] / $values[$count - 2] - 1) * 100, 4) : null;
    }

    /**
     * Série inteira guardada, em ordem de data.
     *
     * @return array<string, float>
     */
    public static function series(string $series): array
    {
        $loaded = self::loaded();

        return $loaded[$series] ??= InvestmentRate::where('series', $series)
            ->orderBy('on')
            ->get(['on', 'value'])
            ->mapWithKeys(fn (InvestmentRate $r) => [$r->on->toDateString() => $r->value])
            ->all();
    }

    public static function store(string $series, string $date, float $value): void
    {
        InvestmentRate::updateOrCreate(['series' => $series, 'on' => $date], ['value' => $value]);
        unset(self::loaded()[$series]);
    }

    /**
     * Baixa o dólar do dia e completa Selic e IPCA desde o último dia guardado
     * (na primeira vez, desde a aplicação de renda fixa mais antiga ou 2 anos atrás).
     *
     * @return array<string, int> Quantos valores novos de cada série.
     */
    public static function sync(): array
    {
        $result = [self::USD => 0, self::SELIC => 0, self::IPCA => 0];

        if (! Brapi::hasToken()) {
            return $result;
        }

        $today = CarbonImmutable::today()->toDateString();

        try {
            $usd = Brapi::usdBrl();
            self::store(self::USD, $usd['date'], $usd['rate']);
            $result[self::USD] = 1;
        } catch (\Throwable $e) {
            Log::warning('brapi: falha ao buscar o dólar', ['erro' => $e->getMessage()]);
        }

        foreach ([self::SELIC => fn ($a, $b) => Brapi::selicHistory($a, $b), self::IPCA => fn ($a, $b) => Brapi::ipcaHistory($a, $b)] as $series => $fetch) {
            $last = InvestmentRate::where('series', $series)->max('on');
            $start = $last ? CarbonImmutable::parse($last)->addDay()->toDateString() : self::firstNeededDate($series);

            if ($start > $today) {
                continue;
            }

            try {
                foreach ($fetch($start, $today) as $on => $value) {
                    InvestmentRate::updateOrCreate(['series' => $series, 'on' => $on], ['value' => $value]);
                    $result[$series]++;
                }
            } catch (\Throwable $e) {
                Log::warning('brapi: falha ao buscar '.$series, ['erro' => $e->getMessage()]);
            }
        }

        self::flush();

        return $result;
    }

    /** Primeiro dia que a renda fixa precisa (a aplicação mais antiga), no máximo 2 anos atrás. */
    private static function firstNeededDate(string $series): string
    {
        $oldest = InvestmentTrade::query()
            ->whereIn('investment_asset_id', InvestmentAsset::where('type', 'fixed_income')->select('id'))
            ->min('traded_on');

        $default = CarbonImmutable::today()->subYears(2);
        $start = $oldest ? CarbonImmutable::parse($oldest)->min($default) : $default;

        // O IPCA vem por mês: começa no mês anterior para ter o valor do primeiro mês.
        return ($series === self::IPCA ? $start->startOfMonth()->subMonth() : $start->subDays(7))->toDateString();
    }
}
