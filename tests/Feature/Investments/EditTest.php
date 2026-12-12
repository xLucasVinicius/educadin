<?php

use App\Enums\DividendKind;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentTrade;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();

    $this->user = User::factory()->premium()->create();
    $this->asset = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'WEGE3']);
    $this->actingAs($this->user);
});

function makeTrade(InvestmentAsset $asset, TradeSide $side, int $quantity, int $price, string $date): InvestmentTrade
{
    return InvestmentTrade::factory()->for($asset, 'asset')->create([
        'user_id' => $asset->user_id, 'side' => $side, 'quantity' => $quantity,
        'unit_price' => $price, 'fees' => 0, 'traded_on' => $date,
    ]);
}

test('editing quantity and price recalculates the average price', function () {
    $trade = makeTrade($this->asset, TradeSide::Buy, 10, 4000, '2026-12-01');

    $component = Livewire::test('pages::investments.show', ['asset' => $this->asset])
        ->call('editTrade', $trade->id)
        ->assertSet('editingTradeId', $trade->id)
        ->assertSet('tradeTicker', 'WEGE3')
        ->assertSet('tradeQuantity', '10')
        ->assertSet('tradePrice', '40,00')
        ->set('tradeQuantity', '20')
        ->set('tradePrice', '45,00')
        ->call('saveTrade')
        ->assertHasNoErrors()
        ->assertSet('editingTradeId', null);

    expect($trade->fresh()->quantity)->toBe(20)
        ->and($trade->fresh()->unit_price)->toBe(4500)
        ->and(InvestmentTrade::count())->toBe(1)
        ->and($component->instance()->position['average'])->toBe(4500);
});

test('an edit that would leave a sale without shares is refused', function () {
    $buy = makeTrade($this->asset, TradeSide::Buy, 10, 4000, '2026-12-01');
    makeTrade($this->asset, TradeSide::Sell, 8, 4200, '2026-12-05');

    Livewire::test('pages::investments.show', ['asset' => $this->asset])
        ->call('editTrade', $buy->id)
        ->set('tradeQuantity', '5')
        ->call('saveTrade')
        ->assertHasErrors('tradeQuantity');

    expect($buy->fresh()->quantity)->toBe(10);
});

test('editing a dividend changes its amount', function () {
    $dividend = InvestmentDividend::factory()->for($this->asset, 'asset')->create(['amount' => 1000, 'kind' => DividendKind::Dividend, 'paid_on' => '2026-12-01']);

    Livewire::test('pages::investments.show', ['asset' => $this->asset])
        ->call('editDividend', $dividend->id)
        ->assertSet('dividendAmount', '10,00')
        ->set('dividendAmount', '12,34')
        ->call('saveDividend')
        ->assertHasNoErrors()
        ->assertSet('editingDividendId', null);

    expect($dividend->fresh()->amount)->toBe(1234)
        ->and(InvestmentDividend::count())->toBe(1);
});

test('trades of another user cannot be edited', function () {
    $other = InvestmentAsset::factory()->create(['ticker' => 'VALE3']);
    $foreign = makeTrade($other, TradeSide::Buy, 10, 6000, '2026-12-01');

    Livewire::test('pages::investments.show', ['asset' => $this->asset])
        ->call('editTrade', $foreign->id)
        ->assertNotFound();

    Livewire::test('pages::investments.index')
        ->call('editTrade', $foreign->id)
        ->assertNotFound();

    expect($foreign->fresh()->quantity)->toBe(10);
});

test('after editing, a new trade creates a new record', function () {
    $trade = makeTrade($this->asset, TradeSide::Buy, 10, 4000, '2026-12-01');

    Livewire::test('pages::investments.show', ['asset' => $this->asset])
        ->call('editTrade', $trade->id)
        ->call('openTrade', 'WEGE3')
        ->assertSet('editingTradeId', null)
        ->assertSet('tradeQuantity', '')
        ->set('tradeQuantity', '5')
        ->set('tradePrice', '41,00')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentTrade::count())->toBe(2)
        ->and($trade->fresh()->quantity)->toBe(10);
});
