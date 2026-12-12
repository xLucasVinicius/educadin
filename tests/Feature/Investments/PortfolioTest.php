<?php

use App\Enums\AssetType;
use App\Enums\DividendKind;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Portfolio;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
});

function buy(InvestmentAsset $asset, int $quantity, int $price, string $date, int $fees = 0): InvestmentTrade
{
    return InvestmentTrade::factory()->for($asset, 'asset')->create([
        'user_id' => $asset->user_id, 'quantity' => $quantity, 'unit_price' => $price, 'fees' => $fees, 'traded_on' => $date,
    ]);
}

function sell(InvestmentAsset $asset, int $quantity, int $price, string $date, int $fees = 0): InvestmentTrade
{
    return InvestmentTrade::factory()->sell()->for($asset, 'asset')->create([
        'user_id' => $asset->user_id, 'quantity' => $quantity, 'unit_price' => $price, 'fees' => $fees, 'traded_on' => $date,
    ]);
}

test('the average price includes fees and is weighted by quantity', function () {
    $asset = InvestmentAsset::factory()->create(['ticker' => 'PETR4']);
    buy($asset, 100, 3000, '2026-10-01', fees: 500);   // 300.005,00 de custo... 3000*100 + 500
    buy($asset, 50, 3600, '2026-11-01');

    $state = Portfolio::replay($asset->fresh()->trades);

    expect($state['quantity'])->toBe(150)
        ->and($state['cost'])->toBe(300500 + 180000)
        ->and($state['average'])->toBe((int) round(480500 / 150));
});

test('selling keeps the average price and records the realized result', function () {
    $asset = InvestmentAsset::factory()->create();
    buy($asset, 100, 1000, '2026-10-01');
    sell($asset, 40, 1500, '2026-11-01', fees: 200);

    $state = Portfolio::replay($asset->fresh()->trades);

    expect($state['quantity'])->toBe(60)
        ->and($state['average'])->toBe(1000)
        ->and($state['cost'])->toBe(60000)
        ->and($state['realized'])->toBe(40 * 1500 - 200 - 40000);
});

test('selling everything zeroes the position', function () {
    $asset = InvestmentAsset::factory()->create();
    buy($asset, 3, 1001, '2026-10-01');
    sell($asset, 3, 900, '2026-10-02');

    $state = Portfolio::replay($asset->fresh()->trades);

    expect($state['quantity'])->toBe(0)->and($state['cost'])->toBe(0)->and($state['average'])->toBe(0);
});

test('selling more than owned at that date is invalid', function () {
    $asset = InvestmentAsset::factory()->create();
    buy($asset, 10, 1000, '2026-11-10');
    sell($asset, 5, 1000, '2026-11-01'); // antes da compra

    expect(Portfolio::isValid($asset->fresh()->trades))->toBeFalse();
});

test('a buy and a sell on the same day are processed buy first', function () {
    $asset = InvestmentAsset::factory()->create();
    sell($asset, 10, 1100, '2026-11-01');
    buy($asset, 10, 1000, '2026-11-01');

    expect(Portfolio::isValid($asset->fresh()->trades))->toBeTrue();
});

test('the price comes from the manual value, then the stored quote, then the last trade', function () {
    $asset = InvestmentAsset::factory()->create(['ticker' => 'VALE3']);
    buy($asset, 1, 6000, '2026-11-01');

    expect(Portfolio::position($asset->fresh())['price_source'])->toBe('trade')
        ->and(Portfolio::position($asset->fresh())['price'])->toBe(6000);

    InvestmentQuote::create(['ticker' => 'VALE3', 'price' => 6200, 'quoted_on' => '2026-12-10']);
    InvestmentQuote::create(['ticker' => 'VALE3', 'price' => 6500, 'quoted_on' => '2026-12-11']);

    expect(Portfolio::position($asset->fresh())['price'])->toBe(6500)
        ->and(Portfolio::position($asset->fresh())['price_source'])->toBe('brapi');

    $asset->update(['manual_price' => 7000, 'manual_price_at' => now()]);

    expect(Portfolio::position($asset->fresh())['price'])->toBe(7000)
        ->and(Portfolio::position($asset->fresh())['price_source'])->toBe('manual');
});

test('the summary adds up value, cost, result and splits by asset type', function () {
    $user = User::factory()->premium()->create();
    $stock = InvestmentAsset::factory()->for($user)->create(['ticker' => 'ITUB4', 'manual_price' => 4000]);
    $fii = InvestmentAsset::factory()->fii()->for($user)->create(['ticker' => 'MXRF11', 'manual_price' => 1000]);
    buy($stock, 10, 3000, '2026-10-01'); // custo 30.000, vale 40.000
    buy($fii, 100, 1050, '2026-10-01');  // custo 105.000, vale 100.000

    $summary = Portfolio::summary($user->id);

    expect($summary['value'])->toBe(140000)
        ->and($summary['cost'])->toBe(135000)
        ->and($summary['result'])->toBe(5000)
        ->and($summary['result_pct'])->toBe(round(5000 / 135000 * 100, 2))
        ->and($summary['by_type'])->toHaveCount(2)
        ->and($summary['by_type'][0]['type'])->toBe(AssetType::Stock)
        ->and($summary['by_type'][0]['percent'])->toBe(28.6);
});

test('closed positions are left out of the portfolio', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    buy($asset, 1, 1000, '2026-10-01');
    sell($asset, 1, 1200, '2026-10-05');

    expect(Portfolio::positions($user->id))->toHaveCount(0)
        ->and(Portfolio::positions($user->id, includeClosed: true))->toHaveCount(1);
});

test('the summary only sees the user own assets', function () {
    $user = User::factory()->premium()->create();
    $other = InvestmentAsset::factory()->create(['manual_price' => 1000]);
    buy($other, 10, 1000, '2026-10-01');

    expect(Portfolio::summary($user->id)['value'])->toBe(0);
});

test('dividends are totaled per month for the last 12 months', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 1500, 'paid_on' => '2026-12-05']);
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'kind' => DividendKind::Jcp, 'amount' => 500, 'paid_on' => '2026-12-10']);
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 700, 'paid_on' => '2026-06-15']);
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 999, 'paid_on' => '2025-11-30']); // fora

    $months = Portfolio::dividendsByMonth($user->id);

    expect($months)->toHaveCount(12)
        ->and($months[0]['month'])->toBe('2026-01')
        ->and($months[11]['total'])->toBe(2000)
        ->and($months[5]['total'])->toBe(700)
        ->and(array_sum(array_column($months, 'total')))->toBe(2700);
});

test('the evolution uses the month-end quote, falling back to the last trade price', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => 'WEGE3']);
    buy($asset, 10, 4000, '2026-10-15');
    buy($asset, 10, 4400, '2026-11-20');
    InvestmentQuote::create(['ticker' => 'WEGE3', 'price' => 4200, 'quoted_on' => '2026-10-30']);
    InvestmentQuote::create(['ticker' => 'WEGE3', 'price' => 5000, 'quoted_on' => '2026-12-11']);

    $evolution = collect(Portfolio::evolution($user->id))->keyBy('month');

    expect($evolution['2026-09']['value'])->toBe(0)
        ->and($evolution['2026-10']['value'])->toBe(10 * 4200)
        ->and($evolution['2026-10']['cost'])->toBe(40000)
        ->and($evolution['2026-11']['value'])->toBe(20 * 4200) // última cotação guardada até 30/11
        ->and($evolution['2026-12']['value'])->toBe(20 * 5000);
});

test('announced dividends of the next months show up as upcoming', function () {
    $user = User::factory()->premium()->create();
    $asset = InvestmentAsset::factory()->for($user)->create();
    buy($asset, 10, 1000, '2026-01-05');
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 1500, 'paid_on' => '2026-12-05']);
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 800, 'paid_on' => '2026-12-28']);   // este mês, a receber
    InvestmentDividend::factory()->for($asset, 'asset')->create(['user_id' => $user->id, 'amount' => 1200, 'paid_on' => '2027-02-15']);  // a receber

    $months = Portfolio::dividendsByMonth($user->id);

    expect($months)->toHaveCount(14)                       // jan/26 … fev/27 (só até o último anunciado)
        ->and($months[11]['current'])->toBeTrue()
        ->and($months[11]['total'])->toBe(1500)
        ->and($months[11]['upcoming'])->toBe(800)
        ->and($months[12]['month'])->toBe('2027-01')
        ->and($months[12]['upcoming'])->toBe(0)
        ->and($months[13]['future'])->toBeTrue()
        ->and($months[13]['upcoming'])->toBe(1200);

    $this->actingAs($user);
    Livewire\Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="div-upcoming-2027-02"', false)
        ->assertSee('data-test="div-tooltip-2026-12"', false)
        ->assertSee('A receber');
});
