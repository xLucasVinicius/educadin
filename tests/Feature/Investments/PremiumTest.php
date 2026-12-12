<?php

use App\Enums\AssetType;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\DividendSync;
use App\Support\QuoteUpdater;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();
});

test('a free user sees the premium notice and the lock in the menu', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('investments.index'))
        ->assertOk()
        ->assertSee('data-test="investments-premium"', false)
        ->assertSee('data-test="investments-lock"', false)
        ->assertDontSee('data-test="new-trade-button"', false)
        ->assertDontSee('data-test="investments-data-kept"', false);
});

test('a premium user does not see the notice nor the lock', function () {
    $this->actingAs(User::factory()->premium()->create());

    $this->get(route('investments.index'))
        ->assertOk()
        ->assertDontSee('data-test="investments-premium"', false)
        ->assertDontSee('data-test="investments-lock"', false)
        ->assertSee('data-test="new-trade-button"', false);
});

test('a free user cannot create trades or dividends, even calling the methods directly', function () {
    $user = User::factory()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'PETR4']);
    $this->actingAs($user);

    Livewire::test('pages::investments.index')
        ->set('tradeTicker', 'PETR4')
        ->set('tradeQuantity', '10')
        ->set('tradePrice', '30,00')
        ->call('saveTrade')
        ->set('dividendAsset', (string) $asset->id)
        ->set('dividendAmount', '10,00')
        ->set('dividendDate', '2026-12-10')
        ->call('saveDividend');

    expect(InvestmentTrade::count())->toBe(0)
        ->and(InvestmentDividend::count())->toBe(0);
});

test('a free user is sent from the asset page to the portfolio', function () {
    $user = User::factory()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    $this->actingAs($user);

    $this->get(route('investments.show', $asset))->assertRedirect(route('investments.index'));
});

test('an expired premium keeps the data and sees that it is saved', function () {
    $user = User::factory()->create(['plan' => 'premium', 'premium_until' => '2026-11-30']);
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'PETR4']);
    $trade = InvestmentTrade::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'side' => TradeSide::Buy, 'quantity' => 10]);
    $this->actingAs($user);

    $this->get(route('investments.index'))
        ->assertSee('data-test="investments-premium"', false)
        ->assertSee('Seus dados de investimentos estão guardados e voltam quando você renovar o Premium.');

    Livewire::test('pages::investments.index')->call('editTrade', $trade->id)->assertSet('editingTradeId', null);

    expect($asset->fresh())->not->toBeNull()
        ->and($trade->fresh())->not->toBeNull();

    // Renovou: volta tudo.
    $user->forceFill(['premium_until' => null])->save();
    $this->get(route('investments.show', $asset))->assertOk()->assertSee('PETR4');
});

test('scheduled quotes and dividends skip tickers held only by users without premium', function () {
    $free = User::factory()->create();
    $premium = User::factory()->premium()->create();
    InvestmentAsset::factory()->for($free)->create(['ticker' => 'MGLU3']);
    $owned = InvestmentAsset::factory()->for($premium)->create(['ticker' => 'PETR4', 'type' => AssetType::Stock]);
    InvestmentTrade::factory()->for($owned, 'asset')->create(['user_id' => $premium->id, 'side' => TradeSide::Buy, 'quantity' => 10, 'traded_on' => '2026-11-01']);

    Http::fake([
        'brapi.dev/api/v2/tickers*' => Http::response(['results' => [[
            'symbol' => 'PETR4', 'name' => 'PETR4', 'assetType' => 'stock', 'subType' => 'stock', 'isActive' => true,
            'quote' => ['lastPrice' => 37.42, 'changePercent' => 0.5],
        ]]]),
        'brapi.dev/api/v2/stocks/dividends*' => Http::response(['results' => [[
            'requestedSymbol' => 'PETR4', 'symbol' => 'PETR4', 'data' => ['cashDividends' => [[
                'label' => 'DIVIDENDO', 'rate' => 1.0, 'lastDatePrior' => '2026-11-20T03:00:00.000Z', 'paymentDate' => '2026-12-05T03:00:00.000Z',
            ]]],
        ]]]),
    ]);

    QuoteUpdater::run();
    DividendSync::run();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'MGLU3'));
    expect(InvestmentQuote::pluck('ticker')->all())->toBe(['PETR4'])
        ->and(InvestmentDividend::sole()->investment_asset_id)->toBe($owned->id);
});
