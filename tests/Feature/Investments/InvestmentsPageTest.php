<?php

use App\Enums\AssetType;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Brapi;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();
});

test('guests are sent to the login', function () {
    $this->get(route('investments.index'))->assertRedirect(route('login'));
});

test('the portfolio page opens with a skeleton and then shows the empty state', function () {
    $this->actingAs(User::factory()->premium()->create())->get(route('investments.index'))
        ->assertOk()
        ->assertSee('data-test="investments-skeleton"', false);

    Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="investments-empty"', false);
});

test('a first buy creates the asset and shows it in the portfolio', function () {
    $user = User::factory()->premium()->create();
    $this->actingAs($user);

    Livewire::test('pages::investments.index')
        ->call('load')
        ->call('openTrade')
        ->set('tradeTicker', ' mxrf11 ')
        ->assertSet('tradeType', 'fii')
        ->set('tradeQuantity', '100')
        ->set('tradePrice', '10,05')
        ->set('tradeFees', '1,00')
        ->call('saveTrade')
        ->assertHasNoErrors()
        ->assertSee('MXRF11')
        ->assertSee('data-test="portfolio-hero"', false);

    $asset = InvestmentAsset::where('user_id', $user->id)->sole();
    expect($asset->ticker)->toBe('MXRF11')
        ->and($asset->type)->toBe(AssetType::Fii)
        ->and($asset->trades()->sole()->unit_price)->toBe(1005)
        ->and($asset->trades()->sole()->fees)->toBe(100);
});

test('a buy of a ticker already owned reuses the asset', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'PETR4']);
    $this->actingAs($user);

    Livewire::test('pages::investments.index')
        ->call('openTrade', 'PETR4')
        ->set('tradeQuantity', '10')
        ->set('tradePrice', '37,00')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentAsset::where('user_id', $user->id)->count())->toBe(1)
        ->and($asset->trades()->count())->toBe(1);
});

test('the trade form validates ticker, quantity, price and date', function () {
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->set('tradeTicker', 'PETROBRAS')
        ->set('tradeQuantity', '0')
        ->set('tradePrice', '0,00')
        ->set('tradeDate', '2027-01-01')
        ->call('saveTrade')
        ->assertHasErrors(['tradeTicker', 'tradeQuantity', 'tradePrice', 'tradeDate']);

    expect(InvestmentAsset::count())->toBe(0);
});

test('selling more than owned is refused', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'ITUB4']);
    InvestmentTrade::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'quantity' => 10, 'traded_on' => '2026-11-01']);
    $this->actingAs($user);

    Livewire::test('pages::investments.index')
        ->call('openTrade', 'ITUB4', 'sell')
        ->set('tradeQuantity', '11')
        ->set('tradePrice', '35,00')
        ->call('saveTrade')
        ->assertHasErrors('tradeQuantity');

    expect($asset->trades()->count())->toBe(1);
});

test('a dividend can be registered for an owned asset only', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    $other = InvestmentAsset::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::investments.index')
        ->call('openDividend', $asset->id)
        ->set('dividendAmount', '12,34')
        ->call('saveDividend')
        ->assertHasNoErrors();

    Livewire::test('pages::investments.index')
        ->call('openDividend')
        ->set('dividendAsset', (string) $other->id)
        ->set('dividendAmount', '5,00')
        ->call('saveDividend')
        ->assertHasErrors('dividendAsset');

    expect(InvestmentDividend::sole()->amount)->toBe(1234)
        ->and(InvestmentDividend::sole()->investment_asset_id)->toBe($asset->id);
});

test('a new B3 asset fetches its first quote from the public search, without the token', function () {
    config(['services.brapi.token' => 'token-de-teste']);
    Http::fake(['brapi.dev/api/v2/tickers*' => Http::response(['results' => [
        tickerResult('WEGE3', 'stock', 'stock', 41.5, longName: 'WEG S.A.'),
    ]])]);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeTicker', 'WEGE3')
        ->set('tradeQuantity', '5')
        ->set('tradePrice', '40,00')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentQuote::where('ticker', 'WEGE3')->value('price'))->toBe(4150)
        ->and(InvestmentAsset::where('ticker', 'WEGE3')->value('name'))->toBe('WEG S.A.');

    // Catálogo e busca da B3 são públicos: nunca levam o token (não gastam a cota).
    Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization'));
});

test('the price field is filled with the stored quote when the ticker is typed', function () {
    InvestmentQuote::create(['ticker' => 'PETR4', 'price' => 3742, 'quoted_on' => '2026-12-11']);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeTicker', 'PETR4')
        ->assertSet('tradePrice', '37,42');
});

test('a price already typed is not replaced', function () {
    InvestmentQuote::create(['ticker' => 'PETR4', 'price' => 3742, 'quoted_on' => '2026-12-11']);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradePrice', '30,00')
        ->set('tradeTicker', 'PETR4')
        ->assertSet('tradePrice', '30,00');
});

test('without a stored quote the B3 price is fetched from the public search', function () {
    Http::fake(['brapi.dev/api/v2/tickers*' => Http::response(['results' => [
        tickerResult('WEGE3', 'stock', 'stock', 41.5, longName: 'WEG S.A.'),
    ]])]);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeTicker', 'WEGE3')
        ->assertSet('tradePrice', '41,50');
});

test('opening the form from the asset page fills the price', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'VALE3', 'manual_price' => 6500]);
    $this->actingAs($user);

    Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('openTrade', 'VALE3')
        ->assertSet('tradePrice', '65,00');
});

function fakeTickerSearch(array $results): void
{
    Http::fake(['brapi.dev/api/v2/tickers*' => Http::response(['results' => $results])]);
}

function tickerResult(string $symbol, string $assetType, string $subType, ?float $price, bool $active = true, ?string $longName = null): array
{
    return [
        'symbol' => $symbol, 'name' => strtoupper($longName ?? $symbol), 'longName' => $longName,
        'assetType' => $assetType, 'subType' => $subType, 'isActive' => $active,
        'quote' => ['lastPrice' => $price, 'changePercent' => null],
    ];
}

test('the ticker search keeps active stocks, FIIs, ETFs and BDRs, with their class', function () {
    fakeTickerSearch([
        tickerResult('MXRF11', 'fund', 'fii', 8.53, longName: 'Maxi Renda FII'),
        tickerResult('PETR4', 'stock', 'stock', 37.42),
        tickerResult('OLDS3', 'stock', 'stock', 1.0, active: false),
        tickerResult('AAPL34', 'bdr', 'bdr', 60.0),
        tickerResult('BOVA11', 'fund', 'etf', 162.49, longName: 'iShares Ibovespa Fundo de Indice'),
        tickerResult('NASD11', 'fund', 'etf', 21.06, longName: 'Trend ETF Nasdaq 100 Investimento no Exterior'),
        tickerResult('ABCD11', 'fund', 'fidc', 10.0),
    ]);

    expect(collect(Brapi::tickers())->map(fn ($t) => [$t['symbol'], $t['type'], $t['price']])->all())->toBe([
        ['MXRF11', 'fii', 853],
        ['PETR4', 'stock', 3742],
        ['AAPL34', 'bdr', 6000],
        ['BOVA11', 'etf', 16249],
        ['NASD11', 'etf_intl', 2106],
    ]);

    Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization'));
});

test('the ticker catalog is downloaded page by page and cached', function () {
    Http::fake(['brapi.dev/api/v2/tickers*' => Http::sequence()
        ->push(['results' => [tickerResult('PETR4', 'stock', 'stock', 37.42)], 'pagination' => ['hasNextPage' => true]])
        ->push(['results' => [tickerResult('MXRF11', 'fund', 'fii', 8.53)], 'pagination' => ['hasNextPage' => false]]),
    ]);

    expect(array_column(Brapi::tickers(), 'symbol'))->toBe(['PETR4', 'MXRF11'])
        ->and(array_column(Brapi::tickers(), 'symbol'))->toBe(['PETR4', 'MXRF11']);

    Http::assertSentCount(2);
});

test('suggestions match only the start of the ticker, from the first letter', function () {
    fakeTickerSearch([
        tickerResult('PETZ3', 'stock', 'stock', 4.0),
        tickerResult('PETR4', 'stock', 'stock', 37.42, longName: 'Petroleo Brasileiro'),
        tickerResult('ITSA4', 'stock', 'stock', 10.0, longName: 'Itausa Petro'),
        tickerResult('CVCB3', 'stock', 'stock', 3.0, longName: 'CVC Brasil Operadora'),
        tickerResult('VALE3', 'stock', 'stock', 60.0),
    ]);
    $this->actingAs(User::factory()->premium()->create());

    $component = Livewire::test('pages::investments.index')->call('openTrade');

    expect(array_column($component->set('tradeTicker', 'pe')->get('tickerOptions'), 'symbol'))->toBe(['PETR4', 'PETZ3'])
        ->and(array_column($component->set('tradeTicker', 'v')->get('tickerOptions'), 'symbol'))->toBe(['VALE3']);
});

test('the user own assets join the suggestions in alphabetical order, without duplicates', function () {
    $user = User::factory()->premium()->create();
    InvestmentAsset::factory()->for($user)->create(['ticker' => 'PETR4', 'type' => AssetType::Stock]);
    InvestmentAsset::factory()->for($user)->create(['ticker' => 'PETZ3', 'type' => AssetType::Stock]);
    fakeTickerSearch([tickerResult('PETR4', 'stock', 'stock', 37.42), tickerResult('PETR3', 'stock', 'stock', 41.0)]);
    $this->actingAs($user);

    $options = Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeTicker', 'pet')
        ->get('tickerOptions');

    expect(array_column($options, 'symbol'))->toBe(['PETR3', 'PETR4', 'PETZ3']);
});

test('picking a suggestion fills ticker, class, price and the name of the new asset', function () {
    fakeTickerSearch([tickerResult('MXRF11', 'fund', 'fii', 8.53, longName: 'Maxi Renda FII')]);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeType', 'stock')
        ->set('tradeTicker', 'MXRF')
        ->call('pickTicker', 'MXRF11')
        ->assertSet('tradeTicker', 'MXRF11')
        ->assertSet('tradeType', 'fii')
        ->assertSet('tradePrice', '8,53')
        ->assertSet('tickerOptions', [])
        ->set('tradeQuantity', '10')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentAsset::where('ticker', 'MXRF11')->value('name'))->toBe('Maxi Renda FII')
        ->and(InvestmentQuote::where('ticker', 'MXRF11')->value('price'))->toBe(853);
});

test('picking a suggestion keeps a price already typed', function () {
    fakeTickerSearch([tickerResult('MXRF11', 'fund', 'fii', 8.53)]);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradePrice', '9,00')
        ->set('tradeTicker', 'MXRF')
        ->call('pickTicker', 'MXRF11')
        ->assertSet('tradePrice', '9,00');
});

test('a brapi error does not break the trade form', function () {
    Http::fake(['brapi.dev/*' => Http::response('erro', 500)]);
    $this->actingAs(User::factory()->premium()->create());

    Livewire::test('pages::investments.index')
        ->call('openTrade')
        ->set('tradeTicker', 'PETR4')
        ->assertSet('tickerOptions', [])
        ->assertSet('tradePrice', '0,00')
        ->set('tradeQuantity', '1')
        ->set('tradePrice', '37,00')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentAsset::where('ticker', 'PETR4')->exists())->toBeTrue();
});

test('the asset page is only visible to its owner', function () {
    $asset = InvestmentAsset::factory()->create();

    $this->actingAs(User::factory()->premium()->create())
        ->get(route('investments.show', $asset))
        ->assertNotFound();

    $this->actingAs($asset->user)
        ->get(route('investments.show', $asset))
        ->assertOk()
        ->assertSee($asset->ticker);
});

test('the manual price overrides the quote and can be cleared', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'VALE3']);
    InvestmentTrade::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'quantity' => 10, 'unit_price' => 6000]);
    InvestmentQuote::create(['ticker' => 'VALE3', 'price' => 6100, 'quoted_on' => '2026-12-11']);
    $this->actingAs($user);

    $component = Livewire::test('pages::investments.show', ['asset' => $asset])
        ->set('manualPrice', '65,00')
        ->call('savePrice')
        ->assertHasNoErrors();

    expect($asset->fresh()->manual_price)->toBe(6500)
        ->and($component->instance()->position['price'])->toBe(6500);

    $component->call('clearPrice');

    expect($asset->fresh()->manual_price)->toBeNull()
        ->and($component->instance()->position['price'])->toBe(6100);
});

test('deleting a buy that a later sell depends on is refused', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    $buy = InvestmentTrade::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'quantity' => 10, 'traded_on' => '2026-10-01']);
    $sell = InvestmentTrade::factory()->sell()->for($asset, 'asset')->create(['user_id' => $user->id, 'quantity' => 5, 'traded_on' => '2026-11-01']);
    $this->actingAs($user);

    $component = Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('confirmDeleteTrade', $buy->id)
        ->call('deleteTrade');

    expect(InvestmentTrade::whereKey($buy->id)->exists())->toBeTrue();

    $component->call('confirmDeleteTrade', $sell->id)->call('deleteTrade');
    $component->call('confirmDeleteTrade', $buy->id)->call('deleteTrade');

    expect($asset->trades()->count())->toBe(0);
});

test('trades of another user cannot be deleted from my asset page', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    $foreign = InvestmentTrade::factory()->create();
    $this->actingAs($user);

    try {
        Livewire::test('pages::investments.show', ['asset' => $asset])
            ->set('deletingTradeId', $foreign->id)
            ->call('deleteTrade');
    } catch (Throwable) {
        // 404: a operação não é deste ativo.
    }

    expect(InvestmentTrade::whereKey($foreign->id)->exists())->toBeTrue();
});

test('deleting the asset removes its trades and dividends', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    InvestmentTrade::factory()->for($asset, 'asset')->create(['user_id' => $user->id]);
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('deleteAsset')
        ->assertRedirect(route('investments.index'));

    expect(InvestmentAsset::count())->toBe(0)
        ->and(InvestmentTrade::count())->toBe(0)
        ->and(InvestmentDividend::count())->toBe(0);
});

test('the sidebar links to investments', function () {
    $this->actingAs(User::factory()->premium()->create())->get(route('dashboard'))
        ->assertSee('data-test="investments-link"', false);
});
