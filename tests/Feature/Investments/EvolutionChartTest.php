<?php

use App\Enums\AssetType;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();

    $this->user = User::factory()->premium()->create();
    $this->actingAs($this->user);

    $buy = function (string $ticker, AssetType $type, int $quantity, int $price): InvestmentAsset {
        $asset = InvestmentAsset::factory()->for($this->user)->create(['ticker' => $ticker, 'type' => $type]);
        InvestmentTrade::factory()->for($asset, 'asset')->create([
            'user_id' => $this->user->id, 'side' => TradeSide::Buy, 'quantity' => $quantity,
            'unit_price' => $price, 'fees' => 0, 'traded_on' => '2026-06-10',
        ]);

        return $asset;
    };

    $buy('PETR4', AssetType::Stock, 10, 3000);   // R$ 300 aplicados
    $buy('MXRF11', AssetType::Fii, 100, 1000);   // R$ 1.000 aplicados
    InvestmentQuote::create(['ticker' => 'PETR4', 'price' => 4000, 'quoted_on' => '2026-12-11']); // ganho
    InvestmentQuote::create(['ticker' => 'MXRF11', 'price' => 900, 'quoted_on' => '2026-12-11']); // perda
});

test('the bar chart follows the selected period', function () {
    $component = Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="evolution-card"', false);

    expect($component->instance()->evolution['months'])->toHaveCount(12);

    $component->set('evoPeriod', '6');
    expect($component->instance()->evolution['months'])->toHaveCount(6)
        ->and(Arr::last($component->instance()->evolution['months'])['short'])->toBe('12/26');

    $component->set('evoPeriod', '24');
    expect($component->instance()->evolution['months'])->toHaveCount(24);
});

test('the bar chart can be filtered by asset type', function () {
    $component = Livewire::test('pages::investments.index')->call('load');
    $last = fn () => Arr::last($component->instance()->evolution['months']);

    expect($last()['cost'])->toBe(130000);

    $component->set('evoType', 'stock');
    expect($last()['cost'])->toBe(30000)
        ->and($last()['gain'])->toBe(10000);

    $component->set('evoType', 'fii');
    expect($last()['cost'])->toBe(100000)
        ->and($last()['gain'])->toBe(-10000);
});

test('invalid selector values fall back to the defaults', function () {
    Livewire::test('pages::investments.index')
        ->set('evoPeriod', '99')
        ->assertSet('evoPeriod', '12')
        ->set('evoType', 'gold')
        ->assertSet('evoType', 'all');
});

test('a capital loss goes below zero', function () {
    $component = Livewire::test('pages::investments.index')->call('load')->set('evoType', 'fii');
    $evo = $component->instance()->evolution;
    $last = end($evo['months']);

    expect($last['gain'])->toBeLessThan(0)
        ->and($evo['ticks'][0]['label'])->toStartWith('-')          // eixo vai abaixo do zero
        ->and($last['gain_top'])->toBe($last['zero'])               // a perda começa no zero…
        ->and(100 - $last['gain_bottom'])->toBeGreaterThan($last['zero']); // …e desce
});

test('without any loss the axis starts at zero, with no negative band', function () {
    $component = Livewire::test('pages::investments.index')->call('load')->set('evoType', 'stock');
    $evo = $component->instance()->evolution;

    expect(collect($evo['ticks'])->pluck('label')->filter(fn ($l) => str_starts_with($l, '-')))->toBeEmpty()
        ->and(collect($evo['ticks'])->contains('zero', true))->toBeFalse()
        ->and(Arr::last($evo['months'])['zero'])->toBe(100.0);
});

test('the negative band goes only down to the loss, rounded', function () {
    // Perda de R$ 833 num patrimônio de ~R$ 100 mil: o eixo vai só até -R$ 1 mil, numa faixa visível.
    InvestmentAsset::query()->delete();
    $asset = InvestmentAsset::factory()->for($this->user)->create(['ticker' => 'HGLG11', 'type' => AssetType::Fii]);
    InvestmentTrade::factory()->for($asset, 'asset')->create([
        'user_id' => $this->user->id, 'side' => TradeSide::Buy, 'quantity' => 1000,
        'unit_price' => 10000, 'fees' => 0, 'traded_on' => '2026-06-10',
    ]);
    InvestmentQuote::create(['ticker' => 'HGLG11', 'price' => 9917, 'quoted_on' => '2026-12-11']); // -R$ 830

    $evo = Livewire::test('pages::investments.index')->call('load')->instance()->evolution;
    $last = Arr::last($evo['months']);

    expect(Money::niceCeil(83300))->toBe(100000)
        ->and(Money::niceCeil(430000))->toBe(500000)
        ->and($evo['ticks'][0]['label'])->toBe('-'.Money::compact(100000))
        ->and(collect($evo['ticks'])->filter(fn ($t) => str_starts_with($t['label'], '-')))->toHaveCount(1)
        ->and($last['zero'])->toBeLessThanOrEqual(85.0)                       // faixa negativa de pelo menos 15%
        ->and($last['gain_bottom'])->toBeLessThan(100 - $last['zero']);        // a perda aparece abaixo do zero
});

test('a small gain stays visible on top of the invested bar', function () {
    InvestmentQuote::create(['ticker' => 'PETR4', 'price' => 3001, 'quoted_on' => '2026-12-11 13:00']);
    InvestmentQuote::where('ticker', 'PETR4')->where('price', 4000)->delete();

    $last = Arr::last(Livewire::test('pages::investments.index')->call('load')->set('evoType', 'stock')->instance()->evolution['months']);

    expect($last['gain'])->toBeGreaterThan(0)
        ->and($last['cost_top'] - $last['gain_top'])->toBeGreaterThanOrEqual(0.8);
});
