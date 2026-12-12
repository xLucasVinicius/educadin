<?php

use App\Support\DividendSync;
use App\Support\MarketRates;
use App\Support\QuoteUpdater;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('investments:update-quotes {tickers?*}', function (array $tickers = []) {
    $tickers = array_map(fn (string $t) => strtoupper(trim($t)), $tickers);
    $count = QuoteUpdater::run($tickers ?: null);

    $this->info("Cotações atualizadas: {$count}.");
})->purpose('Atualiza as cotações (brapi.dev) dos ativos que alguém tem na carteira');

// Algumas vezes por dia útil, no horário de Brasília ("investments.quote_times"
// em config/educadin.php). A B3 vem do catálogo público (sem gastar cota); só
// Stocks/ETFs em dólar (1 consulta por ticker) e cripto (1 consulta) gastam.
foreach (config('educadin.investments.quote_times', []) as $time) {
    Schedule::command('investments:update-quotes')
        ->weekdays()
        ->dailyAt($time)
        ->timezone('America/Sao_Paulo')
        ->withoutOverlapping();
}

Artisan::command('investments:sync-dividends {tickers?*}', function (array $tickers = []) {
    $tickers = array_map(fn (string $t) => strtoupper(trim($t)), $tickers);
    $events = DividendSync::run($tickers ?: null);

    $this->info("Eventos de proventos recebidos da brapi: {$events}.");
})->purpose('Lança os proventos automáticos (brapi.dev) dos ativos que alguém tem na carteira');

// Uma vez por semana (sábado 08:00 por padrão: "investments.dividends_day" e
// "investments.dividends_time"). Mexer numa operação também sincroniza na hora.
Schedule::command('investments:sync-dividends')
    ->weeklyOn((int) config('educadin.investments.dividends_day', 6), config('educadin.investments.dividends_time', '08:00'))
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();

Artisan::command('investments:sync-rates', function () {
    $result = MarketRates::sync();

    $this->info("Dólar: {$result['usd']}, Selic: {$result['selic']}, IPCA: {$result['ipca']} valores novos.");
})->purpose('Guarda dólar, Selic e IPCA do dia (brapi.dev), para Stocks e renda fixa');

// Uma vez por dia útil, para todos os usuários juntos (3 consultas).
Schedule::command('investments:sync-rates')
    ->weekdays()
    ->dailyAt(config('educadin.investments.rates_time', '18:45'))
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();
