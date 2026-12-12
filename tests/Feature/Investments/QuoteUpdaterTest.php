<?php

use App\Enums\AssetType;
use App\Models\InvestmentAsset;
use App\Models\InvestmentQuote;
use App\Support\Brapi;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo('2026-12-11 15:00:00');
    Http::preventStrayRequests();
    config(['services.brapi.token' => 'token-de-teste', 'services.brapi.per_request' => 1]);
});

function brapiResponse(string $ticker, float $price, string $name = 'Empresa S.A.'): array
{
    return ['results' => [[
        'requestedSymbol' => $ticker,
        'symbol' => $ticker,
        'changed' => false,
        'data' => ['shortName' => $name, 'longName' => $name, 'regularMarketPrice' => $price, 'regularMarketTime' => '2026-12-11T17:30:00.000Z'],
    ]]];
}

function catalogItem(string $symbol, float $price, ?float $change = null, string $subType = 'stock'): array
{
    return ['symbol' => $symbol, 'name' => $symbol, 'longName' => 'Empresa '.$symbol, 'assetType' => $subType === 'fii' ? 'fund' : 'stock', 'subType' => $subType, 'isActive' => true, 'quote' => ['lastPrice' => $price, 'changePercent' => $change]];
}

test('B3 quotes come from the public catalog, without the token, once per day', function () {
    InvestmentAsset::factory()->create(['ticker' => 'PETR4']);
    InvestmentAsset::factory()->create(['ticker' => 'PETR4']); // outro usuário, mesmo ticker

    Http::fake(['brapi.dev/api/v2/tickers*' => Http::response(['results' => [catalogItem('PETR4', 37.42, -1.25)]])]);

    $this->artisan('investments:update-quotes')->assertSuccessful();
    $this->artisan('investments:update-quotes')->assertSuccessful();

    Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'stocks/quote'));

    expect(InvestmentQuote::count())->toBe(1)
        ->and(InvestmentQuote::first()->price)->toBe(3742)
        ->and(InvestmentQuote::first()->change_pct)->toBe(-1.25)
        ->and(InvestmentQuote::first()->quoted_on->toDateString())->toBe('2026-12-11')
        ->and(InvestmentAsset::where('ticker', 'PETR4')->pluck('name')->unique()->all())->toBe(['Empresa PETR4']);
});

test('many B3 tickers download the whole catalog instead of one search each', function () {
    foreach (['PETR4', 'VALE3', 'ITUB4', 'WEGE3'] as $ticker) {
        InvestmentAsset::factory()->create(['ticker' => $ticker]);
    }

    Http::fake(['brapi.dev/api/v2/tickers*' => Http::response(['results' => [
        catalogItem('PETR4', 37.42), catalogItem('VALE3', 61.05), catalogItem('ITUB4', 35.5), catalogItem('BBAS3', 28.0),
    ], 'pagination' => ['hasNextPage' => false]])]);

    $this->artisan('investments:update-quotes')->expectsOutputToContain('Cotações atualizadas: 3.')->assertSuccessful();

    Http::assertSentCount(1);
    expect(InvestmentQuote::orderBy('ticker')->pluck('ticker')->all())->toBe(['ITUB4', 'PETR4', 'VALE3']);
});

test('stocks in dollars use the token, one request per ticker, and unknown ones are skipped', function () {
    InvestmentAsset::factory()->create(['ticker' => 'AAPL', 'type' => AssetType::StockIntl, 'currency' => 'USD']);
    InvestmentAsset::factory()->create(['ticker' => 'XPTO', 'type' => AssetType::StockIntl, 'currency' => 'USD']);

    Http::fake([
        Brapi::URL.'?symbols=XPTO' => Http::response(['error' => true, 'message' => 'Não encontrado'], 404),
        Brapi::URL.'?symbols=AAPL' => Http::response(brapiResponse('AAPL', 338.65, 'Apple Inc.')),
    ]);

    $this->artisan('investments:update-quotes')->expectsOutputToContain('Cotações atualizadas: 1.')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token-de-teste') && str_contains($request->url(), 'symbols=AAPL'));
    expect(InvestmentQuote::pluck('price', 'ticker')->all())->toBe(['AAPL' => 33865]);
});

test('several dollar tickers go in one request when the plan allows it', function () {
    config(['services.brapi.per_request' => 10]);
    InvestmentAsset::factory()->create(['ticker' => 'AAPL', 'type' => AssetType::StockIntl, 'currency' => 'USD']);
    InvestmentAsset::factory()->create(['ticker' => 'VOO', 'type' => AssetType::EtfIntl, 'currency' => 'USD']);

    Http::fake([Brapi::URL.'*' => Http::response(['results' => [
        ...brapiResponse('AAPL', 338.65)['results'],
        ...brapiResponse('VOO', 648.43)['results'],
    ]])]);

    $this->artisan('investments:update-quotes')->assertSuccessful();

    Http::assertSentCount(1);
    expect(InvestmentQuote::orderBy('ticker')->pluck('price', 'ticker')->all())->toBe(['AAPL' => 33865, 'VOO' => 64843]);
});

test('all cryptocurrencies go in a single request, priced in reais', function () {
    InvestmentAsset::factory()->create(['ticker' => 'BTC', 'type' => AssetType::Crypto]);
    InvestmentAsset::factory()->create(['ticker' => 'ETH', 'type' => AssetType::Crypto]);

    Http::fake([Brapi::CRYPTO_URL.'*' => Http::response(['coins' => [
        ['coin' => 'BTC', 'coinName' => 'Bitcoin', 'currency' => 'BRL', 'regularMarketPrice' => 275298.945034, 'regularMarketChangePercent' => 0.835, 'regularMarketTime' => '2026-12-11T17:30:00.000Z'],
        ['coin' => 'ETH', 'coinName' => 'Ethereum', 'currency' => 'BRL', 'regularMarketPrice' => 8456.884, 'regularMarketChangePercent' => 0.08, 'regularMarketTime' => '2026-12-11T17:30:00.000Z'],
    ]])]);

    $this->artisan('investments:update-quotes')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'coin=BTC,ETH') && str_contains($request->url(), 'currency=BRL'));
    expect(InvestmentQuote::orderBy('ticker')->pluck('price', 'ticker')->all())->toBe(['BTC' => 27529895, 'ETH' => 845688]);
});

test('fixed income has no quote to fetch', function () {
    InvestmentAsset::factory()->create(['ticker' => 'RF-ABC', 'type' => AssetType::FixedIncome, 'fi_index' => 'cdi', 'fi_rate' => 100]);

    $this->artisan('investments:update-quotes')->expectsOutputToContain('Cotações atualizadas: 0.')->assertSuccessful();

    Http::assertNothingSent();
});

test('without tickers in any portfolio nothing is requested', function () {
    $this->artisan('investments:update-quotes')->expectsOutputToContain('Cotações atualizadas: 0.')->assertSuccessful();

    Http::assertNothingSent();
});
