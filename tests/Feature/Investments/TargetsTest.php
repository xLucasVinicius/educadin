<?php

use App\Enums\AssetType;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTarget;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\Portfolio;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();

    $this->user = User::factory()->premium()->create();

    // R$ 600 em ações e R$ 400 em FIIs: 60% / 40%.
    foreach ([['PETR4', AssetType::Stock, 60000], ['MXRF11', AssetType::Fii, 40000]] as [$ticker, $type, $value]) {
        $asset = InvestmentAsset::factory()->for($this->user)->create(['ticker' => $ticker, 'type' => $type]);
        InvestmentTrade::factory()->for($asset, 'asset')->create([
            'user_id' => $this->user->id, 'side' => TradeSide::Buy, 'quantity' => 100,
            'unit_price' => intdiv($value, 100), 'fees' => 0, 'traded_on' => '2026-06-10',
        ]);
        InvestmentQuote::create(['ticker' => $ticker, 'price' => intdiv($value, 100), 'quoted_on' => '2026-12-11']);
    }
});

function target(User $user, AssetType $type, int $percent): void
{
    InvestmentTarget::factory()->for($user)->create(['type' => $type, 'percent' => $percent]);
}

test('the allocation compares current and target per class, in percentage points', function () {
    target($this->user, AssetType::Stock, 5500);       // 60% atual => +5 pp
    target($this->user, AssetType::Fii, 4020);         // 40% atual => -0,2 pp => na meta
    target($this->user, AssetType::Crypto, 480);       // sem ativo => 0% atual, -4,8 pp

    $classes = collect(Portfolio::allocation($this->user->id)['classes'])->keyBy(fn ($c) => $c['type']->value);

    expect($classes['stock'])->toMatchArray(['current' => 60.0, 'target' => 55.0, 'diff' => 5.0, 'status' => 'above'])
        ->and($classes['fii'])->toMatchArray(['current' => 40.0, 'target' => 40.2, 'diff' => -0.2, 'status' => 'ok'])
        ->and($classes['crypto'])->toMatchArray(['current' => 0.0, 'target' => 4.8, 'diff' => -4.8, 'status' => 'below'])
        ->and($classes)->not->toHaveKey('etf');
});

test('a class without a target has no target (it does not count as zero)', function () {
    target($this->user, AssetType::Stock, 10000);

    $alloc = Portfolio::allocation($this->user->id);
    $fii = collect($alloc['classes'])->firstWhere('type', AssetType::Fii);

    expect($alloc['has_targets'])->toBeTrue()
        ->and($fii['target'])->toBeNull()
        ->and($fii['diff'])->toBeNull()
        ->and($fii['status'])->toBeNull()
        ->and($alloc['target_slices'])->toHaveCount(1);
});

test('valid targets are saved at once, with comma decimals', function () {
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')->call('load')
        ->call('openTargets')
        ->set('targets.stock', '62,5')
        ->set('targets.fii', '37,5')
        ->call('saveTargets')
        ->assertHasNoErrors();

    expect($this->user->investmentTargets()->pluck('percent', 'type')->all())->toEqualCanonicalizing(['stock' => 6250, 'fii' => 3750]);
});

test('an empty or zero field removes that class target', function () {
    target($this->user, AssetType::Fii, 3000);
    target($this->user, AssetType::Stock, 7000);
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')->call('load')
        ->call('openTargets')
        ->assertSet('targets.fii', '30')
        ->set('targets.stock', '100')
        ->set('targets.fii', '0')
        ->call('saveTargets')
        ->assertHasNoErrors();

    expect($this->user->investmentTargets()->pluck('percent', 'type')->all())->toBe(['stock' => 10000]);
});

test('targets that do not add up to 100% are refused', function () {
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')->call('load')
        ->call('openTargets')
        ->set('targets.stock', '60')
        ->set('targets.fii', '30')
        ->call('saveTargets')
        ->assertHasErrors('targets');

    Livewire::test('pages::investments.index')->call('load')
        ->call('openTargets')
        ->set('targets.stock', '150')
        ->set('targets.fii', '-50')
        ->call('saveTargets')
        ->assertHasErrors(['targets.stock', 'targets.fii']);

    expect($this->user->investmentTargets()->count())->toBe(0);
});

test('a free user cannot save targets', function () {
    $free = User::factory()->create();
    $this->actingAs($free);

    Livewire::test('pages::investments.index')
        ->set('targets', ['stock' => '100'])
        ->call('saveTargets');

    expect($free->investmentTargets()->count())->toBe(0);
});

test('the portfolio shows the double donut and the differences when there are targets', function () {
    $this->actingAs($this->user);

    Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="set-targets-button"', false)
        ->assertDontSee('data-test="double-donut"', false);

    target($this->user, AssetType::Stock, 5500);
    target($this->user, AssetType::Fii, 4500);

    Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="double-donut"', false)
        ->assertSee('data-test="edit-targets-button"', false)
        ->assertSee('data-test="target-slice-stock"', false)
        ->assertSee('Fora: atual · Dentro: meta')
        ->assertSee('+5 pp')
        ->assertSee('−5 pp');
});
