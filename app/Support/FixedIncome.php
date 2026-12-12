<?php

namespace App\Support;

use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentTrade;
use Carbon\CarbonImmutable;

/**
 * Renda fixa "na curva": o valor cresce pela taxa contratada, em dias úteis (base 252),
 * com a Selic e o IPCA guardados por dia. Sem preço de mercado (o Tesouro Direto
 * vendido antes do vencimento pode valer diferente).
 *
 * Cada aplicação é um lote; o resgate tira dos lotes mais antigos primeiro.
 * IR regressivo por lote, sobre o ganho: 22,5% até 180 dias, 20% até 360,
 * 17,5% até 720 e 15% depois. LCI, LCA e títulos isentos não pagam IR.
 * Feriados e IOF (resgate antes de 30 dias) não entram na conta.
 */
class FixedIncome
{
    public const KINDS = [
        'cdb' => 'CDB',
        'lci' => 'LCI',
        'lca' => 'LCA',
        'tesouro_selic' => 'Tesouro Selic',
        'tesouro_ipca' => 'Tesouro IPCA+',
        'tesouro_pre' => 'Tesouro Prefixado',
        'debenture' => 'Debênture',
        'other' => 'Outro',
    ];

    public const INDEXES = [
        'cdi' => 'Pós-fixado (% do CDI)',
        'pre' => 'Prefixado (% a.a.)',
        'ipca' => 'IPCA + % a.a.',
        'selic' => 'Selic + % a.a.',
    ];

    /** Indexador que cada tipo costuma ter (sugestão no formulário). */
    public const DEFAULT_INDEX = ['tesouro_selic' => 'selic', 'tesouro_ipca' => 'ipca', 'tesouro_pre' => 'pre'];

    /** Tipos isentos de IR para pessoa física. */
    public const EXEMPT_KINDS = ['lci', 'lca'];

    /** O CDI fica uns 0,10 ponto abaixo da Selic meta. */
    public const CDI_SPREAD = 0.10;

    /** Fatores já calculados nesta requisição (chave do título => [Y-m-d => fator]), no container. */
    private static function memo(): \ArrayObject
    {
        if (! app()->bound('investments.fixed-income')) {
            app()->scoped('investments.fixed-income', fn () => new \ArrayObject);
        }

        return app('investments.fixed-income');
    }

    public static function flush(): void
    {
        self::memo()->exchangeArray([]);
    }

    /** Texto curto da taxa: "110% do CDI", "12,5% a.a.", "IPCA + 6,2%", "Selic + 0,1%". */
    public static function rateLabel(InvestmentAsset $asset): string
    {
        $rate = rtrim(rtrim(number_format((float) $asset->fi_rate, 4, ',', '.'), '0'), ',');

        return match ($asset->fi_index) {
            'cdi' => $rate.'% do CDI',
            'pre' => $rate.'% a.a.',
            'ipca' => 'IPCA + '.$rate.'%',
            'selic' => 'Selic + '.$rate.'%',
            default => $rate.'%',
        };
    }

    /** Fator de um dia útil, com a taxa anual do dia. */
    public static function dailyFactor(string $index, float $rate, float $selic, float $ipca): float
    {
        $cdi = max(0.0, $selic - self::CDI_SPREAD);
        $daily = fn (float $annual) => (1 + $annual / 100) ** (1 / 252);

        return match ($index) {
            'cdi' => 1 + ($rate / 100) * ($daily($cdi) - 1),
            'pre' => $daily($rate),
            'ipca' => $daily($ipca) * $daily($rate),
            'selic' => $daily($cdi) * $daily($rate),
            default => 1.0,
        };
    }

    /** Fator acumulado desde a primeira aplicação até o dia (1 no dia da aplicação; para de render no vencimento). */
    public static function factor(InvestmentAsset $asset, CarbonImmutable $date): float
    {
        $series = self::factors($asset);
        $day = $date->toDateString();

        if ($series === [] || $day < array_key_first($series)) {
            return 1.0;
        }

        return $series[$day] ?? end($series);
    }

    /**
     * Fator por dia corrido (fins de semana repetem o último dia útil), da primeira aplicação até hoje.
     *
     * @return array<string, float>
     */
    private static function factors(InvestmentAsset $asset): array
    {
        $trades = $asset->relationLoaded('trades') ? $asset->trades : $asset->trades()->get();
        $start = $trades->min(fn (InvestmentTrade $t) => $t->traded_on->toDateString());

        if (! $start) {
            return [];
        }

        $key = implode('|', [$asset->id, $start, $asset->fi_index, $asset->fi_rate, $asset->maturity_on?->toDateString(), CarbonImmutable::today()->toDateString()]);

        $memo = self::memo();

        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $selic = MarketRates::series(MarketRates::SELIC);
        $ipca = MarketRates::series(MarketRates::IPCA);
        $selicNow = $selic === [] ? MarketRates::FALLBACK[MarketRates::SELIC] : reset($selic);
        $ipcaNow = $ipca === [] ? MarketRates::FALLBACK[MarketRates::IPCA] : reset($ipca);

        $day = CarbonImmutable::parse($start);
        $end = CarbonImmutable::today();
        $maturity = $asset->maturity_on ? CarbonImmutable::parse($asset->maturity_on) : null;
        $factor = 1.0;
        $out = [$day->toDateString() => 1.0];

        while ($day < $end) {
            $day = $day->addDay();
            $iso = $day->toDateString();

            // Taxa do dia: anda nas séries até o dia (o último valor conhecido vale).
            while ($selic !== [] && array_key_first($selic) <= $iso) {
                $selicNow = array_shift($selic);
            }
            while ($ipca !== [] && array_key_first($ipca) <= $iso) {
                $ipcaNow = array_shift($ipca);
            }

            if ($day->isWeekday() && ($maturity === null || $day <= $maturity)) {
                $factor *= self::dailyFactor((string) $asset->fi_index, (float) $asset->fi_rate, $selicNow, $ipcaNow);
            }

            $out[$iso] = $factor;
        }

        return $memo[$key] = $out;
    }

    /** Alíquota de IR pelo prazo da aplicação, em dias corridos. */
    public static function taxRate(int $days): float
    {
        return match (true) {
            $days <= 180 => 0.225,
            $days <= 360 => 0.20,
            $days <= 720 => 0.175,
            default => 0.15,
        };
    }

    /**
     * Posição do título no dia: valor bruto, IR, valor líquido, aplicado e resgates.
     * Lança \DomainException se um resgate passar do saldo do dia.
     *
     * @return array{quantity: int, cost: int, value: int, tax: int, net: int, realized: int, average: int, last_price: int|null}
     */
    public static function state(InvestmentAsset $asset, ?CarbonImmutable $until = null, ?iterable $trades = null): array
    {
        $until ??= CarbonImmutable::today();
        $trades = collect($trades ?? ($asset->relationLoaded('trades') ? $asset->trades : $asset->trades()->get()));

        // As operações (inclusive uma ainda não salva) definem o primeiro dia do fator.
        $probe = $asset->replicate()->setRelation('trades', $trades);
        $probe->id = $asset->id;
        $factorAt = fn (CarbonImmutable $d) => self::factor($probe, $d);

        $sorted = $trades
            ->filter(fn (InvestmentTrade $t) => $t->traded_on->lessThanOrEqualTo($until))
            ->sortBy([
                fn ($a, $b) => $a->traded_on <=> $b->traded_on,
                fn ($a, $b) => ($a->side === TradeSide::Sell) <=> ($b->side === TradeSide::Sell),
                fn ($a, $b) => ($a->id ?? PHP_INT_MAX) <=> ($b->id ?? PHP_INT_MAX),
            ]);

        /** @var array<int, array{units: float, cost: float, date: CarbonImmutable}> $lots */
        $lots = [];
        $realized = 0;

        foreach ($sorted as $trade) {
            $amount = $trade->unit_price;
            $f = $factorAt($trade->traded_on);

            if ($trade->side === TradeSide::Buy) {
                $lots[] = ['units' => $amount / $f, 'cost' => (float) $amount, 'date' => $trade->traded_on];

                continue;
            }

            $balance = array_sum(array_column($lots, 'units')) * $f;

            if ($amount > $balance + 0.5) {
                throw new \DomainException(sprintf(
                    'Em %s o resgate de %s passa do saldo de %s.',
                    $trade->traded_on->format('d/m/Y'),
                    Money::format($amount),
                    Money::format((int) round($balance)),
                ));
            }

            // Tira dos lotes mais antigos primeiro.
            $remaining = $amount / $f;
            $removedCost = 0.0;

            foreach ($lots as $i => $lot) {
                if ($remaining <= 1e-9) {
                    break;
                }

                $take = min($lot['units'], $remaining);
                $share = $lot['units'] > 0 ? $take / $lot['units'] : 0;
                $removedCost += $lot['cost'] * $share;
                $lots[$i]['units'] -= $take;
                $lots[$i]['cost'] -= $lot['cost'] * $share;
                $remaining -= $take;
            }

            $lots = array_values(array_filter($lots, fn ($l) => $l['units'] > 1e-6));
            $realized += (int) round($amount - $removedCost);
        }

        $f = $factorAt($until);
        $value = 0.0;
        $cost = 0.0;
        $tax = 0.0;

        foreach ($lots as $lot) {
            $lotValue = $lot['units'] * $f;
            $value += $lotValue;
            $cost += $lot['cost'];

            if (! $asset->tax_exempt && $lotValue > $lot['cost']) {
                $tax += ($lotValue - $lot['cost']) * self::taxRate((int) $lot['date']->diffInDays($until));
            }
        }

        $value = (int) round($value);
        $tax = (int) round($tax);

        return [
            'quantity' => $lots === [] ? 0 : 1,
            'cost' => (int) round($cost),
            'value' => $value,
            'tax' => $tax,
            'net' => $value - $tax,
            'realized' => $realized,
            'average' => (int) round($cost),
            'last_price' => null,
        ];
    }

    /** Rendimento do último dia útil, em % (a "variação do dia" da renda fixa). */
    public static function dayChange(InvestmentAsset $asset): ?float
    {
        $today = CarbonImmutable::today();
        $last = $today->isWeekday() ? $today : $today->previousWeekday();
        $before = $last->previousWeekday();
        $a = self::factor($asset, $before);
        $b = self::factor($asset, $last);

        return $a > 0 ? round(($b / $a - 1) * 100, 4) : null;
    }
}
