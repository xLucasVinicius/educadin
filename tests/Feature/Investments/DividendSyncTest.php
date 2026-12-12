<?php

use App\Enums\AssetType;
use App\Enums\DividendKind;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentTrade;
use App\Models\User;
use App\Support\DividendSync;
use App\Support\Portfolio;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Http::preventStrayRequests();
    $this->user = User::factory()->premium()->create();
});

function cashDividend(string $label, float $rate, string $recordDate, ?string $paymentDate): array
{
    return [
        'label' => $label, 'rate' => $rate,
        'lastDatePrior' => $recordDate.'T03:00:00.000Z',
        'exDate' => null,
        'paymentDate' => $paymentDate ? $paymentDate.'T03:00:00.000Z' : null,
    ];
}

function fakeStockDividends(string $symbol, array $cash): void
{
    Http::fake(['brapi.dev/api/v2/stocks/dividends*' => Http::response(['results' => [[
        'requestedSymbol' => $symbol, 'symbol' => $symbol, 'data' => ['cashDividends' => $cash],
    ]]])]);
}

function holding(User $user, string $ticker, array $buys, AssetType $type = AssetType::Stock): InvestmentAsset
{
    $asset = InvestmentAsset::factory()->for($user)->create(['ticker' => $ticker, 'type' => $type]);

    foreach ($buys as [$quantity, $date, $side]) {
        InvestmentTrade::factory()->for($asset, 'asset')->create([
            'user_id' => $user->id, 'side' => $side ?? TradeSide::Buy, 'quantity' => $quantity,
            'unit_price' => 3000, 'fees' => 0, 'traded_on' => $date,
        ]);
    }

    return $asset;
}

test('the amount uses the shares held on the record date', function () {
    $asset = holding($this->user, 'PETR4', [[100, '2026-11-01', null], [50, '2026-11-25', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);

    expect(DividendSync::run())->toBe(1);

    $dividend = InvestmentDividend::sole();
    expect($dividend->amount)->toBe(5000) // 100 cotas × R$ 0,50; a compra depois da data com não conta
        ->and($dividend->quantity)->toBe(100)
        ->and($dividend->kind)->toBe(DividendKind::Dividend)
        ->and($dividend->source)->toBe('brapi')
        ->and($dividend->paid_on->toDateString())->toBe('2026-12-05')
        ->and($dividend->record_date->toDateString())->toBe('2026-11-20')
        ->and($dividend->asset->is($asset))->toBeTrue();
});

test('nothing is created for a record date before the first buy', function () {
    holding($this->user, 'PETR4', [[100, '2026-11-25', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);

    DividendSync::run();

    expect(InvestmentDividend::count())->toBe(0);
});

test('JCP is stored net of 15 percent income tax', function () {
    holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [cashDividend('JCP', 1.0, '2026-11-20', '2026-12-05')]);

    DividendSync::run();

    expect(InvestmentDividend::sole()->amount)->toBe(8500)
        ->and(InvestmentDividend::sole()->kind)->toBe(DividendKind::Jcp);
});

test('FIIs use the FII endpoint and become income', function () {
    holding($this->user, 'MXRF11', [[200, '2026-10-01', null]], AssetType::Fii);
    Http::fake(['brapi.dev/api/v2/fii/dividends*' => Http::response(['dividends' => [
        ['symbol' => 'MXRF11', ...cashDividend('RENDIMENTO', 0.095, '2026-11-30', '2026-12-14')],
    ]])]);

    DividendSync::run();

    Http::assertSent(fn ($request) => str_contains($request->url(), 'fii/dividends'));
    expect(InvestmentDividend::sole()->amount)->toBe(1900)
        ->and(InvestmentDividend::sole()->kind)->toBe(DividendKind::Income);
});

test('events without payment date or of other kinds are ignored', function () {
    holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [
        cashDividend('DIVIDENDO', 0.5, '2026-11-20', null),
        cashDividend('AMORTIZAÇÃO', 0.5, '2026-11-20', '2026-12-05'),
    ]);

    expect(DividendSync::run())->toBe(0)
        ->and(InvestmentDividend::count())->toBe(0);
});

test('running twice does not duplicate', function () {
    holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);

    DividendSync::run();
    DividendSync::run();

    expect(InvestmentDividend::count())->toBe(1);
});

test('a dividend edited by the person is not overwritten', function () {
    $asset = holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);
    DividendSync::run();
    $this->actingAs($this->user);

    Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('editDividend', InvestmentDividend::sole()->id)
        ->set('dividendAmount', '49,00')
        ->call('saveDividend')
        ->assertHasNoErrors();

    DividendSync::run();

    expect(InvestmentDividend::sole()->amount)->toBe(4900)
        ->and(InvestmentDividend::sole()->edited_at)->not->toBeNull();
});

test('an automatic dividend deleted by the person does not come back', function () {
    $asset = holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);
    DividendSync::run();
    $this->actingAs($this->user);

    Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('confirmDeleteDividend', InvestmentDividend::sole()->id)
        ->call('deleteDividend');

    DividendSync::run();

    expect(InvestmentDividend::count())->toBe(1)
        ->and(InvestmentDividend::sole()->dismissed_at)->not->toBeNull()
        ->and($asset->dividends()->count())->toBe(0)
        ->and(Portfolio::position($asset->fresh())['dividends'])->toBe(0);
});

test('upcoming dividends stay out of the totals and show as to receive', function () {
    $asset = holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [
        cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05'),
        cashDividend('DIVIDENDO', 1.0, '2026-12-01', '2027-01-20'),
    ]);
    DividendSync::run();
    $this->actingAs($this->user);

    $summary = Portfolio::summary($this->user->id);
    expect($summary['dividends_12m'])->toBe(5000)
        ->and($summary['dividends_upcoming'])->toBe(10000)
        ->and(array_sum(array_column(Portfolio::dividendsByMonth($this->user->id), 'total')))->toBe(5000)
        ->and(Portfolio::position($asset->fresh())['dividends'])->toBe(5000);

    Livewire::test('pages::investments.index')->call('load')
        ->assertSee('data-test="dividends-upcoming"', false);

    Livewire::test('pages::investments.show', ['asset' => $asset])
        ->assertSee('a receber')
        ->assertSee('automático');
});

test('changing a trade updates the automatic dividend', function () {
    $asset = holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    fakeStockDividends('PETR4', [cashDividend('DIVIDENDO', 0.5, '2026-11-20', '2026-12-05')]);
    DividendSync::run();
    $this->actingAs($this->user);

    $component = Livewire::test('pages::investments.show', ['asset' => $asset])
        ->call('editTrade', $asset->trades()->sole()->id)
        ->set('tradeQuantity', '300')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentDividend::sole()->amount)->toBe(15000);

    // Com a data da compra depois da data com, o provento automático sai.
    $component->call('editTrade', $asset->trades()->sole()->id)
        ->set('tradeDate', '2026-11-25')
        ->call('saveTrade')
        ->assertHasNoErrors();

    expect(InvestmentDividend::count())->toBe(0);
});

test('a brapi error does not break the sync', function () {
    holding($this->user, 'PETR4', [[100, '2026-11-01', null]]);
    holding($this->user, 'MXRF11', [[100, '2026-10-01', null]], AssetType::Fii);
    Http::fake([
        'brapi.dev/api/v2/stocks/dividends*' => Http::response(['error' => true], 401),
        'brapi.dev/api/v2/fii/dividends*' => Http::response(['dividends' => [
            ['symbol' => 'MXRF11', ...cashDividend('RENDIMENTO', 0.1, '2026-11-30', '2026-12-10')],
        ]]),
    ]);

    expect(DividendSync::run())->toBe(1)
        ->and(InvestmentDividend::sole()->amount)->toBe(1000);
});
