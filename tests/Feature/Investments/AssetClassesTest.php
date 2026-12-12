<?php

use App\Enums\AssetType;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentRate;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Brapi;
use App\Support\DividendSync;
use App\Support\FixedIncome;
use App\Support\MarketRates;
use App\Support\Portfolio;
use App\Support\Qty;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 15:00:00');
    Http::preventStrayRequests();
    MarketRates::flush();
    FixedIncome::flush();
    $this->user = User::factory()->premium()->create();
});

function tradeFor(InvestmentAsset $asset, string $side, int|float $quantity, int $price, string $date, ?float $fx = null, int $fees = 0): InvestmentTrade
{
    return InvestmentTrade::create([
        'user_id' => $asset->user_id, 'investment_asset_id' => $asset->id, 'side' => $side,
        'quantity' => $quantity, 'unit_price' => $price, 'fees' => $fees, 'fx_rate' => $fx, 'traded_on' => $date,
    ]);
}

/** Fator de referência: produto do fator diário em cada dia útil depois de $from até $to. */
function expectedFactor(string $from, string $to, callable $daily): float
{
    $factor = 1.0;
    $day = CarbonImmutable::parse($from);

    while ($day < CarbonImmutable::parse($to)) {
        $day = $day->addDay();
        if ($day->isWeekday()) {
            $factor *= $daily($day);
        }
    }

    return $factor;
}

test('quantities read and print in Brazilian format with up to 8 decimals', function () {
    expect(Qty::parse('0,0035'))->toBe(0.0035)
        ->and(Qty::parse('1.250,5'))->toBe(1250.5)
        ->and(Qty::parse('0.005'))->toBe(0.005)
        ->and(Qty::parse('10'))->toBe(10.0)
        ->and(Qty::parse('1,2,3'))->toBeNull()
        ->and(Qty::format(0.00350000))->toBe('0,0035')
        ->and(Qty::format(1250))->toBe('1.250')
        ->and(Qty::norm(3.0))->toBe(3);
});

test('fractional crypto keeps every cent through buys and sells', function () {
    $btc = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'BTC', 'type' => AssetType::Crypto]);
    tradeFor($btc, 'buy', 0.005, 27529895, '2026-10-01');       // 137.649,475 → R$ 1.376,49
    tradeFor($btc, 'buy', 0.0035, 25000000, '2026-11-01');      // R$ 875,00
    tradeFor($btc, 'sell', 0.0025, 28000000, '2026-12-01');     // R$ 700,00

    $state = Portfolio::replay($btc->fresh()->trades);

    expect($state['quantity'])->toBe(0.006)
        ->and($state['cost'])->toBe(225149 - (int) round(225149 * 0.0025 / 0.0085))
        ->and($state['realized'])->toBe(70000 - (int) round(225149 * 0.0025 / 0.0085));

    tradeFor($btc, 'sell', 0.006, 28000000, '2026-12-02');
    $closed = Portfolio::replay($btc->fresh()->trades);

    // Vendido tudo: sem custo sobrando e o lucro soma exatamente entradas − saídas.
    expect($closed['quantity'])->toBe(0)
        ->and($closed['cost'])->toBe(0)
        ->and($closed['realized'])->toBe(70000 + 168000 - 225149);

    expect(fn () => Portfolio::replay([...$btc->fresh()->trades, new InvestmentTrade(['side' => 'sell', 'quantity' => 0.0001, 'unit_price' => 1, 'fees' => 0, 'traded_on' => '2026-12-03'])]))
        ->toThrow(DomainException::class, '0,0001');
});

test('stocks in dollars: cost by the dollar of each trade, value by the dollar of today', function () {
    MarketRates::store(MarketRates::USD, '2026-12-10', 5.60);
    MarketRates::store(MarketRates::USD, '2026-12-11', 5.74);
    $aapl = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'AAPL', 'type' => AssetType::StockIntl, 'currency' => 'USD']);
    tradeFor($aapl, 'buy', 10, 30000, '2026-06-01', fx: 5.0, fees: 100);   // US$ 3.001 a R$ 5,00
    tradeFor($aapl, 'buy', 0.5, 32000, '2026-09-01', fx: 5.5);             // fracionada
    InvestmentQuote::create(['ticker' => 'AAPL', 'price' => 33865, 'change_pct' => -0.81, 'quoted_on' => '2026-12-11']);

    $p = Portfolio::position($aapl->fresh(['trades', 'latestQuote']));

    expect($p['cost'])->toBe(1500500 + 88000)
        ->and($p['native_average'])->toBe((int) round((300100 + 16000) / 10.5))
        ->and($p['native_price'])->toBe(33865)
        ->and($p['price'])->toBe((int) round(33865 * 5.74))
        ->and($p['value'])->toBe((int) round(10.5 * (int) round(33865 * 5.74)))
        // Variação do dia junta a do ativo (−0,81%) e a do dólar (5,60 → 5,74).
        ->and($p['day_change'])->toBe(round(((1 - 0.0081) * (1 + round((5.74 / 5.60 - 1) * 100, 4) / 100) - 1) * 100, 4));
});

test('a prefixed CDB grows by business days and pays regressive income tax', function () {
    $cdb = InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => 'RF-PRE', 'type' => AssetType::FixedIncome, 'name' => 'CDB Pré', 'fi_kind' => 'cdb', 'fi_index' => 'pre', 'fi_rate' => 12,
    ]);
    tradeFor($cdb, 'buy', 1, 100000, '2026-01-05');

    $factor = expectedFactor('2026-01-05', '2026-12-11', fn () => 1.12 ** (1 / 252));
    $state = FixedIncome::state($cdb->fresh());
    $value = (int) round(100000 * $factor);

    expect($state['cost'])->toBe(100000)
        ->and($state['value'])->toBe($value)
        ->and($state['tax'])->toBe((int) round(($value - 100000) * 0.20)) // 340 dias: 20%
        ->and($state['net'])->toBe($value - (int) round(($value - 100000) * 0.20));

    expect(FixedIncome::taxRate(180))->toBe(0.225)
        ->and(FixedIncome::taxRate(181))->toBe(0.20)
        ->and(FixedIncome::taxRate(720))->toBe(0.175)
        ->and(FixedIncome::taxRate(721))->toBe(0.15);
});

test('a post-fixed CDB at 110% of CDI follows the stored Selic, and LCA is tax exempt', function () {
    MarketRates::store(MarketRates::SELIC, '2026-01-01', 15.0);
    MarketRates::store(MarketRates::SELIC, '2026-07-01', 14.0);

    $make = fn (string $ticker, bool $exempt) => tap(InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => $ticker, 'type' => AssetType::FixedIncome, 'name' => $ticker, 'fi_kind' => $exempt ? 'lca' : 'cdb',
        'fi_index' => 'cdi', 'fi_rate' => 110, 'tax_exempt' => $exempt,
    ]), fn ($a) => tradeFor($a, 'buy', 1, 500000, '2026-03-02'));

    $cdb = $make('RF-CDI', false);
    $lca = $make('RF-LCA', true);

    $factor = expectedFactor('2026-03-02', '2026-12-11', fn (CarbonImmutable $d) => 1 + 1.10 * ((1 + ($d->toDateString() >= '2026-07-01' ? 13.9 : 14.9) / 100) ** (1 / 252) - 1));
    $value = (int) round(500000 * $factor);

    expect(FixedIncome::state($cdb->fresh())['value'])->toBe($value)
        ->and(FixedIncome::state($cdb->fresh())['tax'])->toBe((int) round(($value - 500000) * 0.20)) // 284 dias
        ->and(FixedIncome::state($lca->fresh())['tax'])->toBe(0)
        ->and(FixedIncome::state($lca->fresh())['net'])->toBe($value);
});

test('Tesouro IPCA+ uses the 12-month IPCA plus the contracted rate', function () {
    MarketRates::store(MarketRates::IPCA, '2026-01-01', 4.5);
    $ipca = InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => 'RF-IPCA', 'type' => AssetType::FixedIncome, 'name' => 'Tesouro IPCA+ 2035', 'fi_kind' => 'tesouro_ipca', 'fi_index' => 'ipca', 'fi_rate' => 6.5,
    ]);
    tradeFor($ipca, 'buy', 1, 200000, '2025-06-02');

    $factor = expectedFactor('2025-06-02', '2026-12-11', fn () => (1.045 ** (1 / 252)) * (1.065 ** (1 / 252)));
    $value = (int) round(200000 * $factor);

    expect(FixedIncome::state($ipca->fresh())['value'])->toBe($value)
        ->and(FixedIncome::state($ipca->fresh())['tax'])->toBe((int) round(($value - 200000) * 0.175)); // 557 dias
});

test('redemptions take from the oldest application first and cannot pass the balance', function () {
    $cdb = InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => 'RF-X', 'type' => AssetType::FixedIncome, 'name' => 'CDB', 'fi_kind' => 'cdb', 'fi_index' => 'pre', 'fi_rate' => 10,
    ]);
    tradeFor($cdb, 'buy', 1, 100000, '2026-01-05');
    tradeFor($cdb, 'buy', 1, 100000, '2026-06-01');

    $f = fn (string $d) => FixedIncome::factor($cdb->fresh(), CarbonImmutable::parse($d));
    $balance = (int) round(100000 * $f('2026-09-01') + 100000 * $f('2026-09-01') / $f('2026-06-01'));
    tradeFor($cdb, 'sell', 1, 100000, '2026-09-01');

    $state = FixedIncome::state($cdb->fresh());
    $removedCost = 100000 / $f('2026-09-01') >= 100000 ? 100000 : 100000 * ((100000 / $f('2026-09-01')) / 100000);

    expect($state['realized'])->toBe((int) round(100000 - $removedCost))
        ->and($state['cost'])->toBe((int) round(200000 - $removedCost));

    expect(fn () => FixedIncome::state($cdb->fresh(), trades: [...$cdb->fresh()->trades, new InvestmentTrade(['side' => 'sell', 'quantity' => 1, 'unit_price' => $balance, 'fees' => 0, 'traded_on' => '2026-09-01'])]))
        ->toThrow(DomainException::class, 'passa do saldo');
});

test('the fixed income form creates the title with its first application', function () {
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')
        ->call('openFixed')
        ->set('fiName', 'LCI Banco Y')
        ->set('fiKind', 'lci')
        ->assertSet('fiExempt', true)
        ->set('fiIndex', 'cdi')
        ->set('fiRate', '95')
        ->set('fiAmount', '2.000,00')
        ->set('fiDate', '2026-11-03')
        ->set('fiMaturity', '2028-11-03')
        ->call('saveFixed')
        ->assertHasNoErrors();

    $asset = InvestmentAsset::sole();

    expect($asset->type)->toBe(AssetType::FixedIncome)
        ->and($asset->ticker)->toStartWith('RF-')
        ->and($asset->fi_rate)->toBe(95.0)
        ->and($asset->tax_exempt)->toBeTrue()
        ->and($asset->maturity_on->toDateString())->toBe('2028-11-03')
        ->and($asset->trades()->sole()->unit_price)->toBe(200000);

    // Tesouro já sugere o indexador.
    Livewire::test('pages::investments.index')->call('openFixed')->set('fiKind', 'tesouro_ipca')->assertSet('fiIndex', 'ipca')->assertSet('fiExempt', false);
});

test('the fixed income form validates name, rate, amount and dates', function () {
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')
        ->call('openFixed')
        ->set('fiRate', 'abc')
        ->set('fiDate', '2027-01-01')
        ->call('saveFixed')
        ->assertHasErrors(['fiName', 'fiRate', 'fiAmount', 'fiDate']);

    expect(InvestmentAsset::count())->toBe(0);
});

test('a partial redemption is saved and one bigger than the balance is refused', function () {
    $cdb = InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => 'RF-R', 'type' => AssetType::FixedIncome, 'name' => 'CDB', 'fi_kind' => 'cdb', 'fi_index' => 'pre', 'fi_rate' => 12,
    ]);
    tradeFor($cdb, 'buy', 1, 100000, '2026-01-05');
    $this->actingAs($this->user);

    Livewire::test('pages::investments.show', ['asset' => $cdb])
        ->call('openFixedTrade', $cdb->id, 'sell')
        ->set('fixedAmount', '5.000,00')
        ->call('saveFixedTrade')
        ->assertHasErrors('fixedAmount')
        ->set('fixedAmount', '300,00')
        ->call('saveFixedTrade')
        ->assertHasNoErrors()
        ->assertSee('Resgate');

    expect($cdb->trades()->where('side', 'sell')->sole()->unit_price)->toBe(30000);
});

test('buying a stock in dollars stores the price in cents of dollar and the dollar of the day', function () {
    MarketRates::store(MarketRates::USD, '2026-12-11', 5.7401);
    config(['services.brapi.token' => 'token-de-teste']);
    Http::fake([Brapi::URL.'*' => Http::response(['results' => [[
        'requestedSymbol' => 'AAPL', 'symbol' => 'AAPL',
        'data' => ['regularMarketPrice' => 338.65, 'regularMarketChangePercent' => -0.81, 'longName' => 'Apple Inc.', 'regularMarketTime' => '2026-12-11T14:00:00Z'],
    ]]])]);
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeType', 'stock_intl')
        ->set('tradeTicker', 'aapl')
        ->call('lookupTicker')
        ->assertSet('tradePrice', '338,65')
        ->assertSet('tradeFx', '5,7401')
        ->set('tradeQuantity', '2,5')
        ->call('saveTrade')
        ->assertHasNoErrors();

    $asset = InvestmentAsset::sole();
    $trade = $asset->trades()->sole();

    expect($asset->currency)->toBe('USD')
        ->and($asset->name)->toBe('Apple Inc.')
        ->and($trade->quantity)->toBe(2.5)
        ->and($trade->unit_price)->toBe(33865)
        ->and($trade->fx_rate)->toBe(5.7401)
        ->and($trade->grossBrl())->toBe((int) round(2.5 * 33865 * 5.7401));
});

test('each class validates its own ticker and quantity format', function () {
    $this->actingAs($this->user);
    Http::fake(['brapi.dev/*' => Http::response(['results' => []])]);

    // B3: quantidade inteira; AAPL não é código da B3.
    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeType', 'stock')
        ->set('tradeTicker', 'AAPL')
        ->set('tradeQuantity', '1,5')
        ->set('tradePrice', '10,00')
        ->call('saveTrade')
        ->assertHasErrors(['tradeTicker', 'tradeQuantity']);

    // Cripto: aceita 0,005.
    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeType', 'crypto')
        ->set('tradeTicker', 'BTC')
        ->set('tradeQuantity', '0,005')
        ->set('tradePrice', '275.000,00')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentAsset::sole()->type)->toBe(AssetType::Crypto)
        ->and(InvestmentAsset::sole()->trades()->sole()->quantity)->toBe(0.005)
        ->and(InvestmentAsset::sole()->trades()->sole()->grossBrl())->toBe(137500);
});

test('crypto suggestions come from the coin list', function () {
    config(['services.brapi.token' => 'token-de-teste']);
    Http::fake([Brapi::CRYPTO_LIST_URL.'*' => Http::response(['coins' => ['BTC', 'BNB', 'ETH', 'BCH']])]);
    $this->actingAs($this->user);

    $options = Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeType', 'crypto')
        ->set('tradeTicker', 'b')
        ->get('tickerOptions');

    expect(array_column($options, 'symbol'))->toBe(['BCH', 'BNB', 'BTC']);
});

test('the portfolio shows one card per class with value, change, return and share', function () {
    $stock = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'PETR4']);
    tradeFor($stock, 'buy', 10, 3000, '2026-06-01');
    InvestmentQuote::create(['ticker' => 'PETR4', 'price' => 3300, 'change_pct' => 1.5, 'quoted_on' => '2026-12-11']);
    $btc = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'BTC', 'type' => AssetType::Crypto]);
    tradeFor($btc, 'buy', 0.001, 30000000, '2026-06-01');
    InvestmentQuote::create(['ticker' => 'BTC', 'price' => 27000000, 'change_pct' => -2.0, 'quoted_on' => '2026-12-11']);
    $this->actingAs($this->user);

    $summary = Portfolio::summary($this->user->id);
    $classes = collect($summary['classes'])->keyBy(fn ($c) => $c['type']->value);

    expect($classes->keys()->all())->toBe(['stock', 'crypto'])
        ->and($classes['stock']['value'])->toBe(33000)
        ->and($classes['stock']['result_pct'])->toBe(10.0)
        ->and($classes['stock']['day_change'])->toBe(1.5)
        ->and($classes['crypto']['result_pct'])->toBe(-10.0)
        ->and($classes['crypto']['percent'])->toBe(round(27000 / 60000 * 100, 1));

    Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="class-card-stock"', false)
        ->assertSee('data-test="class-card-crypto"', false)
        ->assertDontSee('data-test="class-card-fii"', false)
        ->assertSee('Meus ativos')
        ->assertSee('Criptomoedas');
});

test('market rates sync stores the dollar, Selic and IPCA, and needs the token', function () {
    MarketRates::sync();
    Http::assertNothingSent();

    config(['services.brapi.token' => 'token-de-teste']);
    Http::fake([
        Brapi::CURRENCY_URL.'*' => Http::response(['currency' => [['fromCurrency' => 'USD', 'toCurrency' => 'BRL', 'bidPrice' => '5.7401', 'updatedAtDate' => '2026-12-11 16:09:20']]]),
        Brapi::SELIC_URL.'*' => Http::response(['prime-rate' => [['date' => '10/12/2026', 'value' => 13.75], ['date' => '11/12/2026', 'value' => 13.75]]]),
        Brapi::INFLATION_URL.'*' => Http::response(['inflation' => [['date' => '01/11/2026', 'value' => 4.82]]]),
    ]);

    $this->artisan('investments:sync-rates')->assertSuccessful();

    expect(MarketRates::usd())->toBe(5.7401)
        ->and(MarketRates::at(MarketRates::SELIC, '2026-12-12'))->toBe(13.75)
        ->and(MarketRates::at(MarketRates::IPCA))->toBe(4.82)
        ->and(InvestmentRate::count())->toBe(4);

    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token-de-teste'));
});

test('automatic dividends only go to stocks and FIIs', function () {
    config(['services.brapi.token' => 'token-de-teste']);
    $etf = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'BOVA11', 'type' => AssetType::Etf]);
    tradeFor($etf, 'buy', 10, 16000, '2026-06-01');
    $btc = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'BTC', 'type' => AssetType::Crypto]);
    tradeFor($btc, 'buy', 0.01, 27000000, '2026-06-01');

    expect(DividendSync::run())->toBe(0);
    Http::assertNothingSent();
    expect(InvestmentDividend::count())->toBe(0);
});

test('dividends sync weekly on saturday and market rates once a weekday', function () {
    $events = collect(app(Schedule::class)->events());
    $dividends = $events->first(fn ($e) => str_contains($e->command ?? '', 'investments:sync-dividends'));
    $rates = $events->first(fn ($e) => str_contains($e->command ?? '', 'investments:sync-rates'));

    [$hour, $minute] = array_map('intval', explode(':', config('educadin.investments.dividends_time')));

    expect($dividends->expression)->toBe("{$minute} {$hour} * * 6")
        ->and($dividends->timezone)->toBe('America/Sao_Paulo')
        ->and($rates->expression)->toBe('45 18 * * 1-5');
});

test('the asset page of a fixed income shows gross, tax and net values on the curve', function () {
    $cdb = InvestmentAsset::factory()->for($this->user)->create([
        'ticker' => 'RF-S', 'type' => AssetType::FixedIncome, 'name' => 'CDB Banco Z', 'fi_kind' => 'cdb', 'fi_index' => 'cdi', 'fi_rate' => 110,
        'maturity_on' => '2028-01-10',
    ]);
    tradeFor($cdb, 'buy', 1, 100000, '2026-01-05');
    $this->actingAs($this->user);

    Livewire::test('pages::investments.show', ['asset' => $cdb])
        ->assertSee('CDB Banco Z')
        ->assertSee('110% do CDI')
        ->assertSee('Valor líquido')
        ->assertSee('IR estimado')
        ->assertSee('Valor na curva')
        ->assertSee('10/01/2028')
        ->assertDontSee('data-test="dividends-list"', false);
});
