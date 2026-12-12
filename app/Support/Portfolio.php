<?php

namespace App\Support;

use App\Enums\AssetType;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTarget;
use App\Models\InvestmentTrade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Cálculos da carteira de investimentos. Tudo em centavos.
 *
 * Preço médio: cada compra soma (quantidade x preço + taxas) ao custo; a venda
 * tira do custo a parte proporcional às cotas vendidas e não muda o preço
 * médio. O lucro da venda (realizado) é o que entrou menos taxas menos o custo
 * proporcional.
 *
 * Ativos em dólar: cada operação vai a reais pelo câmbio do dia dela (custo) e
 * a cotação vai a reais pelo dólar de hoje (valor). Quantidades podem ter até
 * 8 casas (cripto). A renda fixa é calculada em FixedIncome.
 */
class Portfolio
{
    /**
     * Refaz as operações em ordem de data e devolve a posição.
     * Lança \DomainException se em algum momento vender mais do que tem.
     *
     * Valores em reais; com $native = true, na moeda do ativo (preço médio em US$ dos Stocks).
     *
     * @param  iterable<InvestmentTrade>  $trades
     * @return array{quantity: int|float, cost: int, average: int, realized: int, last_price: int|null, last_fx: float}
     */
    public static function replay(iterable $trades, ?CarbonImmutable $until = null, bool $native = false): array
    {
        $sorted = collect($trades)
            ->filter(fn (InvestmentTrade $t) => $until === null || $t->traded_on->lessThanOrEqualTo($until))
            ->sortBy([
                fn ($a, $b) => $a->traded_on <=> $b->traded_on,
                // No mesmo dia, compras antes das vendas.
                fn ($a, $b) => ($a->side === TradeSide::Sell) <=> ($b->side === TradeSide::Sell),
                fn ($a, $b) => ($a->id ?? PHP_INT_MAX) <=> ($b->id ?? PHP_INT_MAX),
            ]);

        $quantity = 0.0;
        $cost = 0;
        $realized = 0;
        $lastPrice = null;
        $lastFx = 1.0;

        foreach ($sorted as $trade) {
            $lastPrice = $trade->unit_price;
            $lastFx = $trade->fx();
            $gross = $native ? $trade->gross() : $trade->grossBrl();
            $fees = $native ? $trade->fees : $trade->feesBrl();

            if ($trade->side === TradeSide::Buy) {
                $quantity += $trade->quantity;
                $cost += $gross + $fees;

                continue;
            }

            if ($trade->quantity > $quantity + Qty::EPSILON) {
                throw new \DomainException(sprintf(
                    'Em %s a venda de %s passa das %s que você tinha.',
                    $trade->traded_on->format('d/m/Y'),
                    Qty::format($trade->quantity),
                    Qty::format($quantity),
                ));
            }

            $removed = (int) round($cost * $trade->quantity / $quantity);
            $realized += $gross - $fees - $removed;
            $cost -= $removed;
            $quantity -= $trade->quantity;

            if (abs($quantity) < Qty::EPSILON) {
                $quantity = 0.0;
                $cost = 0;
            }
        }

        $quantity = Qty::norm($quantity);

        return [
            'quantity' => $quantity,
            'cost' => $cost,
            'average' => $quantity > 0 ? (int) round($cost / $quantity) : 0,
            'realized' => $realized,
            'last_price' => $lastPrice,
            'last_fx' => $lastFx,
        ];
    }

    /** As operações continuam válidas (nunca vende mais do que tem)? */
    public static function isValid(iterable $trades): bool
    {
        try {
            self::replay($trades);

            return true;
        } catch (\DomainException) {
            return false;
        }
    }

    /**
     * Cotação em uso e de onde veio: manual, brapi ou o preço da última operação.
     * "price" é em reais (dólar de hoje para ativos em US$); "native" é na moeda do ativo.
     *
     * @return array{price: int|null, native: int|null, source: string, at: \DateTimeInterface|null, change: float|null}
     */
    public static function price(InvestmentAsset $asset, ?int $lastTradePrice = null): array
    {
        $fx = $asset->isUsd() ? MarketRates::usd() : 1.0;
        $out = fn (?int $native, string $source, $at, ?float $change = null) => [
            'price' => $native === null ? null : (int) round($native * $fx),
            'native' => $native,
            'source' => $source,
            'at' => $at,
            'change' => $change,
        ];

        if ($asset->manual_price !== null) {
            return $out($asset->manual_price, 'manual', $asset->manual_price_at);
        }

        $quote = $asset->relationLoaded('latestQuote') ? $asset->latestQuote : $asset->latestQuote()->first();

        if ($quote) {
            $change = $quote->change_pct;

            // Em dólar, a variação do dia soma a do ativo e a do câmbio.
            if ($change !== null && $asset->isUsd() && ($usd = MarketRates::usdChange()) !== null) {
                $change = round(((1 + $change / 100) * (1 + $usd / 100) - 1) * 100, 4);
            }

            return $out($quote->price, 'brapi', $quote->market_time ?? $quote->quoted_on, $change);
        }

        return $out($lastTradePrice, 'trade', null);
    }

    /**
     * Posição de cada ativo do usuário, com cotação e rentabilidade.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function positions(int $userId, bool $includeClosed = false): Collection
    {
        $assets = InvestmentAsset::where('user_id', $userId)
            ->with(['trades', 'latestQuote'])
            ->withSum(['dividends as dividends_total' => fn ($q) => $q->received()], 'amount')
            ->orderBy('ticker')
            ->get();

        return $assets
            ->map(fn (InvestmentAsset $asset) => self::position($asset))
            ->filter(fn (array $p) => $includeClosed || $p['quantity'] > 0)
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public static function position(InvestmentAsset $asset): array
    {
        if ($asset->isFixedIncome()) {
            return self::fixedPosition($asset);
        }

        $state = self::replay($asset->trades);
        $price = self::price($asset, $state['last_price']);
        $value = (int) round($state['quantity'] * (int) ($price['price'] ?? $state['average']));
        $result = $value - $state['cost'];
        // Só os já pagos; os "a receber" ficam fora dos totais.
        $dividends = (int) ($asset->dividends_total ?? $asset->dividends()->received()->sum('amount'));

        return [
            'asset' => $asset,
            'id' => $asset->id,
            'ticker' => $asset->ticker,
            'name' => $asset->name,
            'type' => $asset->type,
            'quantity' => $state['quantity'],
            'average' => $state['average'],
            'cost' => $state['cost'],
            'price' => $price['price'],
            'price_source' => $price['source'],
            'price_at' => $price['at'],
            'value' => $value,
            'result' => $result,
            'result_pct' => $state['cost'] > 0 ? round($result / $state['cost'] * 100, 2) : null,
            'realized' => $state['realized'],
            'dividends' => $dividends,
            'day_change' => $price['change'],
            'native_price' => $price['native'],
            'native_average' => $asset->isUsd() ? self::replay($asset->trades, native: true)['average'] : null,
            'currency' => $asset->currency,
            'tax' => 0,
            'net' => $value,
        ];
    }

    /**
     * Posição da renda fixa, na curva, com o IR que seria descontado hoje.
     *
     * @return array<string, mixed>
     */
    private static function fixedPosition(InvestmentAsset $asset): array
    {
        $state = FixedIncome::state($asset);
        $result = $state['value'] - $state['cost'];

        return [
            'asset' => $asset,
            'id' => $asset->id,
            'ticker' => $asset->ticker,
            'name' => $asset->name,
            'type' => $asset->type,
            'quantity' => $state['quantity'],
            'average' => $state['cost'],
            'cost' => $state['cost'],
            'price' => $state['value'],
            'price_source' => 'curve',
            'price_at' => null,
            'value' => $state['value'],
            'result' => $result,
            'result_pct' => $state['cost'] > 0 ? round($result / $state['cost'] * 100, 2) : null,
            'realized' => $state['realized'],
            'dividends' => 0,
            'day_change' => $state['quantity'] > 0 ? FixedIncome::dayChange($asset) : null,
            'native_price' => null,
            'native_average' => null,
            'currency' => 'BRL',
            'tax' => $state['tax'],
            'net' => $state['net'],
        ];
    }

    /**
     * Resumo da carteira: patrimônio, investido, resultado e divisão por tipo.
     *
     * @return array<string, mixed>
     */
    public static function summary(int $userId): array
    {
        $positions = self::positions($userId);
        $value = (int) $positions->sum('value');
        $cost = (int) $positions->sum('cost');
        $result = $value - $cost;

        $start = 0.0;
        $byType = collect(AssetType::cases())
            ->map(function (AssetType $type) use ($positions, $value, &$start) {
                $typeValue = (int) $positions->where('type', $type)->sum('value');
                $percent = $value > 0 ? $typeValue / $value * 100 : 0;
                $item = [
                    'type' => $type,
                    'label' => $type->label(),
                    'color' => $type->color(),
                    'value' => $typeValue,
                    'percent' => round($percent, 1),
                    'start' => round($start, 3),
                ];
                $start += $percent;

                return $item;
            })
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values()
            ->all();

        // Um card por classe: quantos ativos, valor, variação do dia (média pelo valor), rentabilidade e fatia.
        $classes = collect(AssetType::cases())
            ->map(function (AssetType $type) use ($positions, $value) {
                $group = $positions->where('type', $type)->values();
                $typeValue = (int) $group->sum('value');
                $typeCost = (int) $group->sum('cost');
                $withChange = $group->filter(fn ($p) => $p['day_change'] !== null && $p['value'] > 0);
                $changeBase = (int) $withChange->sum('value');

                return [
                    'type' => $type,
                    'label' => $type->label(),
                    'icon' => $type->icon(),
                    'color' => $type->color(),
                    'positions' => $group,
                    'count' => $group->count(),
                    'value' => $typeValue,
                    'cost' => $typeCost,
                    'result' => $typeValue - $typeCost,
                    'result_pct' => $typeCost > 0 ? round(($typeValue - $typeCost) / $typeCost * 100, 2) : null,
                    'day_change' => $changeBase > 0 ? round($withChange->sum(fn ($p) => $p['day_change'] * $p['value']) / $changeBase, 2) : null,
                    'percent' => $value > 0 ? round($typeValue / $value * 100, 1) : 0.0,
                ];
            })
            ->filter(fn (array $c) => $c['count'] > 0)
            ->values()
            ->all();

        return [
            'positions' => $positions,
            'classes' => $classes,
            'value' => $value,
            'cost' => $cost,
            'result' => $result,
            'result_pct' => $cost > 0 ? round($result / $cost * 100, 2) : null,
            'by_type' => $byType,
            'dividends_12m' => (int) InvestmentDividend::where('user_id', $userId)
                ->received()
                ->where('paid_on', '>', now()->subYear()->toDateString())
                ->sum('amount'),
            'dividends_upcoming' => (int) InvestmentDividend::where('user_id', $userId)->upcoming()->sum('amount'),
        ];
    }

    /** Diferença (em pontos percentuais) abaixo da qual a classe está "na meta". */
    public const TARGET_TOLERANCE = 0.5;

    /**
     * Atual × meta por classe de ativo. Entram as classes com ativos e as que têm meta
     * (sem ativo, aparecem com 0% atual). Classe sem meta fica com target e diff nulos.
     * Também devolve as fatias da meta (start/percent) para o anel de dentro da rosca.
     *
     * @param  array<string, mixed>|null  $summary  resultado de summary(), para não recalcular
     * @return array{has_targets: bool, classes: array<int, array<string, mixed>>, target_slices: array<int, array<string, mixed>>}
     */
    public static function allocation(int $userId, ?array $summary = null): array
    {
        $summary ??= self::summary($userId);
        $targets = InvestmentTarget::where('user_id', $userId)->get()->keyBy(fn (InvestmentTarget $t) => $t->type->value);
        $byType = collect($summary['by_type'])->keyBy(fn (array $s) => $s['type']->value);
        $total = (int) $summary['value'];

        $classes = collect(AssetType::cases())
            ->filter(fn (AssetType $type) => ($byType[$type->value]['value'] ?? 0) > 0 || $targets->has($type->value))
            ->map(function (AssetType $type) use ($byType, $targets, $total) {
                $value = (int) ($byType[$type->value]['value'] ?? 0);
                $current = $total > 0 ? round($value / $total * 100, 1) : 0.0;
                $target = $targets->has($type->value) ? $targets[$type->value]->percent / 100 : null;
                $diff = $target === null ? null : round($current - $target, 1);

                return [
                    'type' => $type,
                    'label' => $type->label(),
                    'color' => $type->color(),
                    'value' => $value,
                    'current' => $current,
                    'target' => $target,
                    'diff' => $diff,
                    'status' => $diff === null ? null : (abs($diff) < self::TARGET_TOLERANCE ? 'ok' : ($diff > 0 ? 'above' : 'below')),
                ];
            })
            ->values();

        $start = 0.0;
        $slices = $classes->filter(fn (array $c) => $c['target'] !== null && $c['target'] > 0)
            ->map(function (array $c) use (&$start) {
                $slice = ['type' => $c['type'], 'label' => $c['label'], 'color' => $c['color'], 'percent' => $c['target'], 'start' => round($start, 3)];
                $start += $c['target'];

                return $slice;
            })
            ->values()
            ->all();

        return ['has_targets' => $targets->isNotEmpty(), 'classes' => $classes->all(), 'target_slices' => $slices];
    }

    /**
     * Proventos por mês: recebidos nos últimos N meses (o atual incluído) e os "a receber"
     * já anunciados, no mês do pagamento (até $ahead meses à frente, só os que têm valor).
     *
     * @return array<int, array{month: string, label: string, short: string, full: string, total: int, upcoming: int, current: bool, future: bool}>
     */
    public static function dividendsByMonth(int $userId, int $months = 12, int $ahead = 3): array
    {
        $now = CarbonImmutable::now()->startOfMonth();
        $from = $now->subMonths($months - 1);
        $byMonth = fn (Collection $items) => $items
            ->groupBy(fn (InvestmentDividend $d) => $d->paid_on->format('Y-m'))
            ->map(fn (Collection $group) => (int) $group->sum('amount'));

        $received = $byMonth(InvestmentDividend::where('user_id', $userId)
            ->received()
            ->where('paid_on', '>=', $from->toDateString())
            ->get(['amount', 'paid_on']));

        $upcoming = $byMonth(InvestmentDividend::where('user_id', $userId)
            ->upcoming()
            ->where('paid_on', '<', $now->addMonths($ahead + 1)->toDateString())
            ->get(['amount', 'paid_on']));

        $item = fn (CarbonImmutable $month) => [
            'month' => $month->format('Y-m'),
            'label' => ucfirst($month->locale('pt_BR')->translatedFormat('M')),
            'short' => $month->format('m/y'),
            'full' => ucfirst($month->locale('pt_BR')->translatedFormat('F \\d\\e Y')),
            'total' => (int) ($received[$month->format('Y-m')] ?? 0),
            'upcoming' => (int) ($upcoming[$month->format('Y-m')] ?? 0),
            'current' => $month->equalTo($now),
            'future' => $month->greaterThan($now),
        ];

        $list = collect(range(0, $months - 1))->map(fn (int $i) => $item($from->addMonths($i)));

        // Meses seguintes só enquanto houver algo anunciado (sem buracos no fim).
        $future = collect(range(1, $ahead))->map(fn (int $i) => $item($now->addMonths($i)));
        $keep = $future->keys()->filter(fn ($k) => $future->slice($k)->contains(fn ($m) => $m['upcoming'] > 0))->all();

        return $list->concat($future->only($keep))->values()->all();
    }

    /**
     * Patrimônio e total investido no fim de cada mês dos últimos N meses.
     * O preço de cada mês é a última cotação guardada até o fim do mês; sem
     * cotação, vale o preço da última operação até ali. O mês atual usa a
     * cotação em uso (manual, brapi ou última operação).
     *
     * @return array<int, array{month: string, label: string, short: string, full: string, value: int, cost: int}>
     */
    public static function evolution(int $userId, int $months = 12, ?AssetType $type = null): array
    {
        $assets = InvestmentAsset::where('user_id', $userId)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->with(['trades', 'latestQuote'])
            ->get();
        $tickers = $assets->pluck('ticker')->unique()->all();
        $from = CarbonImmutable::now()->startOfMonth()->subMonths($months - 1);

        $usdHistory = $assets->contains(fn (InvestmentAsset $a) => $a->isUsd());

        $quotes = InvestmentQuote::whereIn('ticker', $tickers)
            ->where('quoted_on', '<=', now()->toDateString())
            ->orderBy('quoted_on')
            ->get(['ticker', 'price', 'quoted_on'])
            ->groupBy('ticker');

        return collect(range(0, $months - 1))->map(function (int $i) use ($from, $assets, $quotes, $months, $usdHistory) {
            $month = $from->addMonths($i);
            $end = $i === $months - 1 ? CarbonImmutable::today() : $month->endOfMonth()->startOfDay();
            $value = 0;
            $cost = 0;

            foreach ($assets as $asset) {
                if ($asset->isFixedIncome()) {
                    $fixed = FixedIncome::state($asset, $end);
                    $value += $fixed['value'];
                    $cost += $fixed['cost'];

                    continue;
                }

                $state = self::replay($asset->trades, $end);

                if ($state['quantity'] == 0) {
                    continue;
                }

                if ($i === $months - 1) {
                    $price = self::price($asset, $state['last_price'])['price'];
                } else {
                    $quote = ($quotes[$asset->ticker] ?? collect())
                        ->last(fn (InvestmentQuote $q) => $q->quoted_on->lessThanOrEqualTo($end));
                    $native = $quote?->price ?? $state['last_price'];
                    // Em dólar: o câmbio do fim do mês, se guardado; senão o da última operação.
                    $fx = ! $asset->isUsd() ? 1.0 : ($usdHistory && MarketRates::has(MarketRates::USD) && array_key_first(MarketRates::series(MarketRates::USD)) <= $end->toDateString()
                        ? MarketRates::usd($end)
                        : $state['last_fx']);
                    $price = $native === null ? null : (int) round($native * $fx);
                }

                $value += (int) round($state['quantity'] * (int) ($price ?? $state['average']));
                $cost += $state['cost'];
            }

            return [
                'month' => $month->format('Y-m'),
                'label' => ucfirst($month->locale('pt_BR')->translatedFormat('M')),
                'short' => $month->format('m/y'),
                'full' => ucfirst($month->locale('pt_BR')->translatedFormat('F \d\e Y')),
                'value' => $value,
                'cost' => $cost,
            ];
        })->all();
    }
}
