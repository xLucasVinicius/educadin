<?php

namespace Database\Seeders;

use App\Enums\AssetType;
use App\Enums\DividendKind;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Brapi;
use App\Support\DividendSync;
use App\Support\FixedIncome;
use App\Support\Portfolio;
use App\Support\QuoteUpdater;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Carteira de demonstração do usuário de teste (test@example.com): ~12 meses de compras e vendas
 * de ações, FIIs, ETFs, BDRs, Stocks em dólar e cripto (fracionada), dois títulos de renda fixa
 * (CDB 110% do CDI e Tesouro IPCA+), cotações de fim de mês, proventos (da brapi quando ela
 * responde, senão manuais) e uma cotação manual. Pode rodar de novo: apaga e recria só os
 * investimentos dele.
 *
 * php artisan db:seed --class=InvestmentDemoSeeder
 *
 * As cotações de fim de mês são de DEMONSTRAÇÃO (a tabela de cotações é compartilhada);
 * a de hoje vem da brapi quando dá.
 */
class InvestmentDemoSeeder extends Seeder
{
    /** Primeiro mês do histórico (índice 0). */
    private const START = '2025-12-01';

    /**
     * Preço de referência (R$) em alguns meses (0 = dez/2025 … 12 = dez/2026); entre eles, linha reta.
     *
     * Ativos em dólar (currency USD): o caminho é em US$.
     *
     * @var array<string, array{type: AssetType, name: string, path: array<int, float>, currency?: string}>
     */
    private const ASSETS = [
        'PETR4' => ['type' => AssetType::Stock, 'name' => 'Petrobras PN', 'path' => [0 => 32.0, 6 => 36.5, 12 => 39.79]],
        'ITUB4' => ['type' => AssetType::Stock, 'name' => 'Itaú Unibanco PN', 'path' => [0 => 35.5, 5 => 33.0, 12 => 38.8]],
        'WEGE3' => ['type' => AssetType::Stock, 'name' => 'WEG ON', 'path' => [0 => 54.0, 4 => 58.0, 12 => 47.48]],
        'VALE3' => ['type' => AssetType::Stock, 'name' => 'Vale ON', 'path' => [0 => 62.0, 3 => 66.0, 8 => 54.0, 12 => 57.99]],
        'BBAS3' => ['type' => AssetType::Stock, 'name' => 'Banco do Brasil ON', 'path' => [0 => 27.0, 6 => 22.0, 12 => 15.3]],
        'MXRF11' => ['type' => AssetType::Fii, 'name' => 'Maxi Renda FII', 'path' => [0 => 9.6, 6 => 9.1, 12 => 8.53]],
        'HGLG11' => ['type' => AssetType::Fii, 'name' => 'CSHG Logística FII', 'path' => [0 => 155.0, 6 => 132.0, 12 => 139.75]],
        'KNRI11' => ['type' => AssetType::Fii, 'name' => 'Kinea Renda Imobiliária FII', 'path' => [0 => 140.0, 6 => 137.0, 12 => 147.97]],
        'XPML11' => ['type' => AssetType::Fii, 'name' => 'XP Malls FII', 'path' => [0 => 105.0, 7 => 80.0, 12 => 86.25]],
        'BOVA11' => ['type' => AssetType::Etf, 'name' => 'iShares Ibovespa', 'path' => [0 => 128.0, 6 => 142.0, 12 => 162.49]],
        'IVVB11' => ['type' => AssetType::EtfIntl, 'name' => 'iShares S&P 500', 'path' => [0 => 365.0, 5 => 390.0, 12 => 459.56]],
        'AAPL34' => ['type' => AssetType::Bdr, 'name' => 'Apple BDR', 'path' => [0 => 72.0, 6 => 84.0, 12 => 97.92]],
        'AAPL' => ['type' => AssetType::StockIntl, 'name' => 'Apple Inc.', 'currency' => 'USD', 'path' => [0 => 255.0, 4 => 230.0, 12 => 338.65]],
        'MSFT' => ['type' => AssetType::StockIntl, 'name' => 'Microsoft Corporation', 'currency' => 'USD', 'path' => [0 => 480.0, 6 => 455.0, 12 => 439.91]],
        'VOO' => ['type' => AssetType::EtfIntl, 'name' => 'Vanguard S&P 500 ETF', 'currency' => 'USD', 'path' => [0 => 560.0, 6 => 600.0, 12 => 648.43]],
        'BTC' => ['type' => AssetType::Crypto, 'name' => 'Bitcoin', 'path' => [0 => 520000.0, 4 => 430000.0, 9 => 350000.0, 12 => 275298.95]],
        'ETH' => ['type' => AssetType::Crypto, 'name' => 'Ethereum', 'path' => [0 => 19000.0, 6 => 12500.0, 12 => 8456.88]],
    ];

    /** Metas por classe (% da carteira), somando 100. */
    private const TARGETS = ['stock' => 25, 'fii' => 20, 'etf' => 10, 'etf_intl' => 10, 'stock_intl' => 15, 'crypto' => 5, 'fixed_income' => 15];

    /** Dólar (R$ por US$) de demonstração nas operações em dólar; entre os pontos, linha reta. */
    private const USD_PATH = [0 => 5.42, 6 => 5.58, 12 => 5.74];

    /**
     * Renda fixa: [nome, tipo, indexador, taxa, vencimento, isento, aplicações [data, R$], resgates [data, R$]].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: float, 4: string|null, 5: bool, 6: array<int, array{0: string, 1: float}>, 7: array<int, array{0: string, 1: float}>}>
     */
    private const FIXED = [
        ['CDB Banco Inter 110% CDI', 'cdb', 'cdi', 110, '2028-01-17', false, [['2026-01-15', 5000.0], ['2026-06-10', 2000.0]], [['2026-09-10', 1000.0]]],
        ['Tesouro IPCA+ 2035', 'tesouro_ipca', 'ipca', 6.8, '2035-05-15', false, [['2025-12-05', 3000.0]], []],
        ['LCA Banco do Brasil 95% CDI', 'lca', 'cdi', 95, '2027-08-02', true, [['2026-08-03', 1500.0]], []],
    ];

    /**
     * Operações: [ticker, data, compra/venda, quantidade, taxas]. O preço sai da linha de referência.
     * Quantidade fracionada em cripto e Stocks; taxas na moeda do ativo.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: int|float, 4: float}>
     */
    private const TRADES = [
        ['PETR4', '2025-12-15', 'buy', 100, 4.90],
        ['PETR4', '2026-03-10', 'buy', 100, 0],
        ['PETR4', '2026-08-20', 'sell', 60, 4.90],   // venda parcial com lucro
        ['PETR4', '2026-10-05', 'buy', 50, 0],
        ['ITUB4', '2026-01-12', 'buy', 150, 4.90],
        ['ITUB4', '2026-05-18', 'buy', 100, 0],
        ['WEGE3', '2026-02-03', 'buy', 40, 0],
        ['WEGE3', '2026-04-22', 'buy', 30, 2.50],
        ['VALE3', '2026-03-25', 'buy', 60, 4.90],
        ['VALE3', '2026-08-12', 'sell', 20, 0],      // venda parcial com prejuízo
        ['VALE3', '2026-09-30', 'buy', 30, 0],
        ['BBAS3', '2025-12-20', 'buy', 200, 4.90],
        ['BBAS3', '2026-07-15', 'sell', 200, 4.90],  // vendido por completo, com prejuízo
        ['MXRF11', '2025-12-10', 'buy', 400, 0],
        ['MXRF11', '2026-03-02', 'buy', 300, 0],
        ['MXRF11', '2026-07-06', 'buy', 300, 0],
        ['HGLG11', '2026-02-10', 'buy', 15, 0],
        ['HGLG11', '2026-06-15', 'buy', 10, 0],
        ['KNRI11', '2026-01-20', 'buy', 12, 0],
        ['KNRI11', '2026-05-05', 'buy', 8, 0],
        ['XPML11', '2026-07-20', 'buy', 20, 0],
        ['XPML11', '2026-08-18', 'buy', 15, 0],
        ['BOVA11', '2026-01-08', 'buy', 10, 4.90],
        ['BOVA11', '2026-06-22', 'buy', 5, 0],
        ['IVVB11', '2026-02-16', 'buy', 4, 0],
        ['IVVB11', '2026-09-08', 'buy', 2, 0],
        ['AAPL34', '2026-03-16', 'buy', 30, 0],
        ['AAPL', '2026-01-20', 'buy', 3, 0],
        ['AAPL', '2026-05-12', 'buy', 2.5, 1.0],      // fracionada, com taxa em US$
        ['MSFT', '2026-04-07', 'buy', 1.75, 0],
        ['VOO', '2026-02-24', 'buy', 1.2, 0],
        ['VOO', '2026-10-14', 'buy', 0.8, 0],
        ['BTC', '2025-12-18', 'buy', 0.0035, 0],
        ['BTC', '2026-06-03', 'buy', 0.0025, 0],
        ['BTC', '2026-10-20', 'sell', 0.001, 0],      // venda parcial com prejuízo
        ['ETH', '2026-02-11', 'buy', 0.08, 0],
    ];

    /** Rendimento mensal por cota (R$) dos FIIs, usado se a brapi não trouxer os proventos. */
    private const FII_INCOME = ['MXRF11' => 0.10, 'HGLG11' => 1.10, 'KNRI11' => 1.00, 'XPML11' => 0.92];

    /**
     * Proventos manuais de ações que a brapi não responde sem token: [ticker, tipo, data com, pagamento, R$ por ação].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string, 4: float}>
     */
    private const STOCK_DIVIDENDS = [
        ['WEGE3', 'jcp', '2026-03-20', '2026-04-15', 0.12],
        ['WEGE3', 'jcp', '2026-06-19', '2026-07-15', 0.13],
        ['WEGE3', 'dividend', '2026-09-18', '2026-10-15', 0.18],
        ['WEGE3', 'jcp', '2026-12-04', '2027-01-15', 0.14],   // a receber
        ['BBAS3', 'dividend', '2026-02-20', '2026-03-10', 0.45],
        ['BBAS3', 'jcp', '2026-06-01', '2026-06-20', 0.30],
    ];

    public function run(): void
    {
        $user = User::where('email', 'test@example.com')->first();

        if (! $user) {
            $this->command?->warn('Usuário test@example.com não existe; nada a fazer.');

            return;
        }

        // Investimentos é do Premium.
        if (! $user->isPremium()) {
            $user->forceFill(['plan' => 'premium', 'premium_until' => null])->save();
        }

        mt_srand(20261211);

        // Recria só os investimentos deste usuário (operações e proventos saem em cascata).
        $user->investmentAssets()->delete();

        // Nos testes automáticos nada vai para a rede.
        $online = ! app()->runningUnitTests();
        $live = $online ? $this->livePrices() : [];

        foreach (self::ASSETS as $ticker => $info) {
            $usd = ($info['currency'] ?? 'BRL') === 'USD';
            $asset = $user->investmentAssets()->create(['ticker' => $ticker, 'type' => $info['type'], 'name' => $info['name'], 'currency' => $usd ? 'USD' : 'BRL']);

            foreach (self::TRADES as [$t, $date, $side, $quantity, $fees]) {
                if ($t !== $ticker) {
                    continue;
                }

                InvestmentTrade::create([
                    'user_id' => $user->id,
                    'investment_asset_id' => $asset->id,
                    'side' => TradeSide::from($side),
                    'quantity' => $quantity,
                    'unit_price' => $this->priceOn($info['path'], CarbonImmutable::parse($date)),
                    'fees' => (int) round($fees * 100),
                    'fx_rate' => $usd ? round($this->priceOn(self::USD_PATH, CarbonImmutable::parse($date)) / 100 + mt_rand(-3, 3) / 100, 4) : null,
                    'traded_on' => $date,
                ]);
            }

            // Stocks em dólar e cripto: com token, a cotação de hoje vem da brapi logo abaixo.
            $this->quotes($ticker, $info['path'], $live[$ticker] ?? null, today: ! ($online && Brapi::hasToken() && ($usd || $info['type'] === AssetType::Crypto)));
        }

        $this->fixedIncome($user);

        // Metas por classe (somam 100%): umas acima, outras abaixo do atual.
        $user->investmentTargets()->delete();
        foreach (self::TARGETS as $type => $percent) {
            $user->investmentTargets()->create(['type' => $type, 'percent' => $percent * 100]);
        }

        // Stocks em dólar e cripto: a cotação de hoje vem da brapi (com token; 1 consulta por Stock e 1 para as criptos).
        if ($online) {
            rescue(fn () => QuoteUpdater::run(['AAPL', 'MSFT', 'VOO', 'BTC', 'ETH']), report: false);
        }

        // Cotação manual para aparecer "manual" na carteira.
        $user->investmentAssets()->where('ticker', 'KNRI11')->update(['manual_price' => 14850, 'manual_price_at' => now()]);

        // Proventos: primeiro a brapi (sem token, PETR4/VALE3/ITUB4 e FIIs respondem); depois os manuais que faltarem.
        if ($online) {
            rescue(fn () => DividendSync::run(array_keys(self::ASSETS)), report: false);
        }
        $this->manualDividends($user);

        $this->command?->info('Carteira de demonstração criada para test@example.com.');
    }

    /** Títulos de renda fixa, com aplicações e um resgate parcial. */
    private function fixedIncome(User $user): void
    {
        foreach (self::FIXED as $i => [$name, $kind, $index, $rate, $maturity, $exempt, $applications, $redemptions]) {
            $asset = $user->investmentAssets()->create([
                'ticker' => 'RF-DEMO'.($i + 1),
                'type' => AssetType::FixedIncome,
                'currency' => 'BRL',
                'name' => $name,
                'fi_kind' => $kind,
                'fi_index' => $index,
                'fi_rate' => $rate,
                'maturity_on' => $maturity,
                'tax_exempt' => $exempt,
            ]);

            foreach ([...array_map(fn ($a) => [...$a, 'buy'], $applications), ...array_map(fn ($r) => [...$r, 'sell'], $redemptions)] as [$date, $amount, $side]) {
                InvestmentTrade::create([
                    'user_id' => $user->id,
                    'investment_asset_id' => $asset->id,
                    'side' => TradeSide::from($side),
                    'quantity' => 1,
                    'unit_price' => (int) round($amount * 100),
                    'fees' => 0,
                    'traded_on' => $date,
                ]);
            }
        }

        FixedIncome::flush();
    }

    /** Último preço de hoje pela brapi (catálogo sem token), em centavos. */
    private function livePrices(): array
    {
        return rescue(fn () => collect(array_keys(array_filter(self::ASSETS, fn ($a) => $a['type']->isB3() || ($a['type'] === AssetType::EtfIntl && ! isset($a['currency'])))))
            ->mapWithKeys(fn ($t) => [$t => collect(Brapi::searchTickers($t))->firstWhere('symbol', $t)['price'] ?? null])
            ->filter()
            ->all(), [], report: false);
    }

    /** Preço (centavos) na linha de referência numa data, sem ruído. */
    private function priceOn(array $path, CarbonImmutable $date): int
    {
        $start = CarbonImmutable::parse(self::START);
        $months = $start->diffInMonths($date->startOfMonth()) + ($date->day - 1) / $date->daysInMonth;
        $keys = array_keys($path);

        foreach ($keys as $i => $k) {
            $next = $keys[$i + 1] ?? null;

            if ($next !== null && $months <= $next) {
                $f = ($months - $k) / ($next - $k);

                return (int) round(($path[$k] + ($path[$next] - $path[$k]) * max(0, $f)) * 100);
            }
        }

        return (int) round(end($path) * 100);
    }

    /** Cotação de fim de mês (dez/2025 a nov/2026, com variação) e a de hoje. */
    private function quotes(string $ticker, array $path, ?int $live, bool $today = true): void
    {
        for ($i = 0; $i < 12; $i++) {
            $day = CarbonImmutable::parse(self::START)->addMonths($i)->endOfMonth();
            $noise = 1 + mt_rand(-150, 150) / 10000;

            InvestmentQuote::updateOrCreate(
                ['ticker' => $ticker, 'quoted_on' => $day->toDateString()],
                ['price' => (int) round($this->priceOn($path, $day) * $noise), 'market_time' => $day->setTime(18, 0)],
            );
        }

        // Hoje: não troca uma cotação real que já exista.
        if ($today && ! InvestmentQuote::where('ticker', $ticker)->whereDate('quoted_on', today())->exists()) {
            InvestmentQuote::create([
                'ticker' => $ticker,
                'quoted_on' => today()->toDateString(),
                'price' => $live ?? $this->priceOn($path, CarbonImmutable::today()),
                'market_time' => now(),
            ]);
        }
    }

    /** Proventos manuais para os ativos que não receberam nada da brapi. */
    private function manualDividends(User $user): void
    {
        $assets = $user->investmentAssets()->with('trades')->withCount('dividends')->get()->keyBy('ticker');

        $add = function (InvestmentAsset $asset, string $kind, CarbonImmutable $record, CarbonImmutable $pay, float $rate): void {
            $quantity = Portfolio::replay($asset->trades, $record->endOfDay())['quantity'];

            if ($quantity <= 0) {
                return;
            }

            InvestmentDividend::create([
                'user_id' => $asset->user_id,
                'investment_asset_id' => $asset->id,
                'kind' => DividendKind::from($kind),
                'amount' => DividendSync::amount($quantity, $rate, $kind),
                'per_share' => $rate,
                'quantity' => $quantity,
                'record_date' => $record->toDateString(),
                'paid_on' => $pay->toDateString(),
            ]);
        };

        // FIIs: rendimento todo mês (data com no último dia útil aproximado, pagamento dia 15 do mês seguinte).
        foreach (self::FII_INCOME as $ticker => $rate) {
            if (($assets[$ticker]->dividends_count ?? 1) > 0) {
                continue;
            }

            for ($i = 0; $i <= 12; $i++) {
                $record = CarbonImmutable::parse(self::START)->addMonths($i)->endOfMonth()->startOfDay();

                if ($record->isAfter(today())) {
                    $record = today();   // anúncio do mês corrente: a receber
                }

                $add($assets[$ticker], 'income', $record, $record->addMonthNoOverflow()->day(15), round($rate * (1 + mt_rand(-5, 5) / 100), 2));

                if ($record->isSameDay(today())) {
                    break;
                }
            }
        }

        foreach (self::STOCK_DIVIDENDS as [$ticker, $kind, $record, $pay, $rate]) {
            if (($assets[$ticker]->dividends_count ?? 1) > 0) {
                continue;
            }

            $add($assets[$ticker], $kind, CarbonImmutable::parse($record), CarbonImmutable::parse($pay), $rate);
        }
    }
}
