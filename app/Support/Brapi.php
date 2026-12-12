<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente da API de cotações da brapi.dev (https://brapi.dev/docs).
 * As cotações têm atraso (cerca de 30 min no plano grátis); nunca chamar de "tempo real".
 */
class Brapi
{
    public const URL = 'https://brapi.dev/api/v2/stocks/quote';

    /** Busca de ativos da B3 (https://brapi.dev/docs/tickers); não exige token e traz o último preço. */
    public const TICKERS_URL = 'https://brapi.dev/api/v2/tickers';

    /** Proventos em dinheiro de ações (cashDividends) e de FIIs (rendimentos). */
    public const STOCK_DIVIDENDS_URL = 'https://brapi.dev/api/v2/stocks/dividends';

    public const FII_DIVIDENDS_URL = 'https://brapi.dev/api/v2/fii/dividends';

    /** Cripto (várias moedas numa consulta só, preço já em real). */
    public const CRYPTO_URL = 'https://brapi.dev/api/v2/crypto';

    public const CRYPTO_LIST_URL = 'https://brapi.dev/api/v2/crypto/available';

    /** Dólar (USD-BRL), Selic e IPCA. */
    public const CURRENCY_URL = 'https://brapi.dev/api/v2/currency';

    public const SELIC_URL = 'https://brapi.dev/api/v2/prime-rate';

    public const INFLATION_URL = 'https://brapi.dev/api/v2/inflation';

    /**
     * Proventos em dinheiro de um ticker, já normalizados. Lança exceção em erro da API.
     * Ignora bonificação, desdobramento, amortização e eventos sem data com ou sem data de pagamento.
     *
     * @return array<int, array{kind: string, label: string, rate: float, record_date: string, payment_date: string}>
     */
    public static function dividends(string $ticker, bool $fii): array
    {
        $ticker = strtoupper($ticker);

        $response = self::request(10)
            ->get($fii ? self::FII_DIVIDENDS_URL : self::STOCK_DIVIDENDS_URL, ['symbols' => $ticker])
            ->throw();

        $items = $fii
            ? collect((array) $response->json('dividends', []))->filter(fn ($d) => strtoupper((string) ($d['symbol'] ?? $ticker)) === $ticker)
            : collect((array) $response->json('results', []))
                ->filter(fn ($r) => strtoupper((string) ($r['symbol'] ?? $r['requestedSymbol'] ?? '')) === $ticker)
                ->flatMap(fn ($r) => (array) ($r['data']['cashDividends'] ?? []));

        return $items
            ->map(function ($d) {
                $label = mb_strtoupper(trim((string) ($d['label'] ?? '')));
                $kind = match (true) {
                    str_contains($label, 'JCP'), str_contains($label, 'JUROS') => 'jcp',
                    str_contains($label, 'DIVIDENDO') => 'dividend',
                    str_contains($label, 'RENDIMENTO') => 'income',
                    default => null,
                };

                return [
                    'kind' => $kind,
                    'label' => $label,
                    'rate' => is_numeric($d['rate'] ?? null) ? (float) $d['rate'] : 0.0,
                    'record_date' => self::brDate($d['lastDatePrior'] ?? null),
                    'payment_date' => self::brDate($d['paymentDate'] ?? null),
                ];
            })
            ->filter(fn ($d) => $d['kind'] && $d['rate'] > 0 && $d['record_date'] && $d['payment_date'])
            ->values()
            ->all();
    }

    /** Data da brapi (meia-noite de Brasília em UTC) como Y-m-d no horário de Brasília. */
    private static function brDate(mixed $value): ?string
    {
        return filled($value)
            ? rescue(fn () => CarbonImmutable::parse((string) $value)->setTimezone(config('app.timezone'))->toDateString(), null, report: false)
            : null;
    }

    /** Itens por página ao baixar o catálogo (a API aceita até 2000). */
    public const CATALOG_PAGE_SIZE = 2000;

    /**
     * Catálogo de ações, FIIs, ETFs e BDRs ativos da B3, guardado por 1 dia.
     * Vem na ordem da brapi (mais negociados primeiro). Qualquer erro devolve [] sem guardar.
     * É público: vai sem o token e não gasta a cota mensal (só tem limite por minuto).
     *
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null, change: float|null}>
     */
    public static function tickers(): array
    {
        return rescue(fn () => Cache::remember('brapi.tickers', now()->addDay(), fn () => self::downloadCatalog()), [], report: false);
    }

    /**
     * Baixa o catálogo agora (para as cotações do dia) e atualiza o guardado. Lança exceção em erro.
     *
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null, change: float|null}>
     */
    public static function freshTickers(): array
    {
        $items = self::downloadCatalog();
        Cache::put('brapi.tickers', $items, now()->addDay());

        return $items;
    }

    /**
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null, change: float|null}>
     */
    private static function downloadCatalog(): array
    {
        $items = [];
        $page = 1;

        do {
            $response = self::publicRequest(15)->get(self::TICKERS_URL, ['page' => $page, 'limit' => self::CATALOG_PAGE_SIZE])->throw();
            array_push($items, ...self::mapTickers((array) $response->json('results', [])));
            $more = (bool) $response->json('pagination.hasNextPage', false);
            $page++;
        } while ($more && $page <= 20);

        Log::info('brapi: catálogo de tickers baixado', ['paginas' => $page - 1, 'tickers' => count($items)]);

        return $items;
    }

    /**
     * Ativos do catálogo cujo código começa com o texto (a partir de 1 letra), em ordem alfabética.
     *
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null}>
     */
    public static function searchTickers(string $q, int $limit = 8): array
    {
        $q = strtoupper(trim($q));

        if ($q === '') {
            return [];
        }

        return collect(self::tickers())
            ->filter(fn ($t) => str_starts_with($t['symbol'], $q))
            ->sortBy('symbol')
            ->take($limit)
            ->values()
            ->all();
    }

    /** Último preço de um ticker da B3, consultado na hora (guardado 15 min), em centavos. */
    public static function lastPrice(string $symbol): ?int
    {
        return self::lastQuote($symbol)['price'] ?? null;
    }

    /**
     * Último preço e variação do dia de um ticker da B3 pela busca pública (sem token, guardado 15 min).
     *
     * @return array{symbol: string, name: string|null, type: string, price: int|null, change: float|null}|null
     */
    public static function lastQuote(string $symbol): ?array
    {
        $symbol = strtoupper(trim($symbol));

        return rescue(fn () => Cache::remember('brapi.last-quote.'.$symbol, now()->addMinutes(15), function () use ($symbol) {
            $response = self::publicRequest(5)->get(self::TICKERS_URL, ['search' => $symbol, 'limit' => 5])->throw();

            return collect(self::mapTickers((array) $response->json('results', [])))->firstWhere('symbol', $symbol);
        }), null, report: false);
    }

    /** Consulta com o token (gasta a cota mensal). */
    private static function request(int $timeout): PendingRequest
    {
        $request = Http::acceptJson()->timeout($timeout);

        return self::hasToken() ? $request->withToken(config('services.brapi.token')) : $request;
    }

    /** Consulta pública (catálogo e busca da B3): nunca manda o token, para não gastar a cota. */
    private static function publicRequest(int $timeout): PendingRequest
    {
        return Http::acceptJson()->timeout($timeout);
    }

    /**
     * Cotação de cripto em reais, todas as moedas numa consulta só (com token).
     *
     * @param  array<int, string>  $coins
     * @return array<string, array{price: int, change: float|null, name: string|null, market_time: CarbonImmutable|null}>
     */
    public static function cryptoQuotes(array $coins): array
    {
        $coins = array_values(array_unique(array_map('strtoupper', array_filter($coins))));

        if ($coins === []) {
            return [];
        }

        $response = self::request(10)->get(self::CRYPTO_URL, ['coin' => implode(',', $coins), 'currency' => 'BRL']);

        if (! $response->successful()) {
            Log::warning('brapi: falha ao buscar cripto', ['moedas' => $coins, 'status' => $response->status()]);

            return [];
        }

        return collect((array) $response->json('coins', []))
            ->filter(fn ($c) => is_numeric($c['regularMarketPrice'] ?? null) && filled($c['coin'] ?? null))
            ->mapWithKeys(fn ($c) => [strtoupper($c['coin']) => [
                'price' => (int) round(((float) $c['regularMarketPrice']) * 100),
                'change' => is_numeric($c['regularMarketChangePercent'] ?? null) ? (float) $c['regularMarketChangePercent'] : null,
                'name' => $c['coinName'] ?? null,
                'market_time' => isset($c['regularMarketTime']) ? CarbonImmutable::parse($c['regularMarketTime'])->setTimezone(config('app.timezone')) : null,
            ]])
            ->all();
    }

    /**
     * Códigos de cripto que a brapi conhece (guardado 7 dias; precisa de token).
     *
     * @return array<int, string>
     */
    public static function cryptoCoins(): array
    {
        if (! self::hasToken()) {
            return self::POPULAR_COINS;
        }

        return rescue(fn () => Cache::remember('brapi.crypto-coins', now()->addDays(7), fn () => collect((array) self::request(10)->get(self::CRYPTO_LIST_URL)->throw()->json('coins', []))
            ->map(fn ($c) => strtoupper((string) $c))
            ->filter(fn ($c) => preg_match('/^[A-Z0-9]{2,10}$/', $c))
            ->values()
            ->all()), self::POPULAR_COINS, report: false);
    }

    /** Criptos mais comuns (lista de reserva quando não dá para baixar a da brapi). */
    public const POPULAR_COINS = ['ADA', 'AVAX', 'BNB', 'BTC', 'DOGE', 'DOT', 'ETH', 'LINK', 'LTC', 'MATIC', 'SOL', 'USDC', 'USDT', 'XRP'];

    /**
     * Dólar comercial (R$ por US$) e o dia dele. Lança exceção em erro.
     *
     * @return array{rate: float, date: string}
     */
    public static function usdBrl(): array
    {
        $item = self::request(10)->get(self::CURRENCY_URL, ['currency' => 'USD-BRL'])->throw()->json('currency.0');

        if (! is_numeric($item['bidPrice'] ?? null)) {
            throw new \RuntimeException('brapi: dólar sem preço');
        }

        return [
            'rate' => (float) $item['bidPrice'],
            'date' => filled($item['updatedAtDate'] ?? null) ? CarbonImmutable::parse($item['updatedAtDate'])->toDateString() : now()->toDateString(),
        ];
    }

    /**
     * Selic (meta, % a.a.) por dia entre as datas. Lança exceção em erro.
     *
     * @return array<string, float> Y-m-d => valor
     */
    public static function selicHistory(string $start, string $end): array
    {
        return self::history(self::SELIC_URL, 'prime-rate', $start, $end);
    }

    /**
     * IPCA acumulado em 12 meses (%), um valor por mês (no dia 1). Lança exceção em erro.
     *
     * @return array<string, float> Y-m-d => valor
     */
    public static function ipcaHistory(string $start, string $end): array
    {
        return self::history(self::INFLATION_URL, 'inflation', $start, $end);
    }

    /**
     * @return array<string, float>
     */
    private static function history(string $url, string $key, string $start, string $end): array
    {
        $response = self::request(15)->get($url, [
            'country' => 'brazil',
            'historical' => 'true',
            'start' => CarbonImmutable::parse($start)->format('d/m/Y'),
            'end' => CarbonImmutable::parse($end)->format('d/m/Y'),
            'sortBy' => 'date',
            'sortOrder' => 'asc',
        ])->throw();

        return collect((array) $response->json($key, []))
            ->filter(fn ($r) => is_numeric($r['value'] ?? null) && filled($r['date'] ?? null))
            ->mapWithKeys(fn ($r) => [CarbonImmutable::createFromFormat('d/m/Y', $r['date'])->toDateString() => (float) $r['value']])
            ->all();
    }

    /**
     * Ações (inclui units), FIIs, ETFs e BDRs ativos, com código da B3 válido.
     * ETF com exposição ao exterior (ex.: IVVB11, NASD11) vira "ETFs Intern.".
     *
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null, change: float|null}>
     */
    private static function mapTickers(array $results): array
    {
        return collect($results)
            ->filter(fn ($r) => ($r['isActive'] ?? false) === true
                && (in_array($r['subType'] ?? null, ['stock', 'unit', 'fii', 'etf', 'bdr'], true) || in_array($r['assetType'] ?? null, ['stock', 'bdr'], true)))
            ->map(fn ($r) => [
                'symbol' => strtoupper((string) ($r['symbol'] ?? '')),
                'name' => ($r['longName'] ?? null) ?: ($r['name'] ?? null),
                'type' => self::catalogType($r),
                'price' => is_numeric($r['quote']['lastPrice'] ?? null) ? (int) round(((float) $r['quote']['lastPrice']) * 100) : null,
                'change' => is_numeric($r['quote']['changePercent'] ?? null) ? round((float) $r['quote']['changePercent'], 4) : null,
            ])
            ->filter(fn ($r) => preg_match('/^[A-Z]{4}\d{1,2}$/', $r['symbol']))
            ->values()
            ->all();
    }

    /** Classe do EducaDin para um item do catálogo da brapi. */
    private static function catalogType(array $r): string
    {
        $name = mb_strtoupper(($r['name'] ?? '').' '.($r['longName'] ?? ''));

        return match (true) {
            ($r['subType'] ?? null) === 'fii' => 'fii',
            ($r['subType'] ?? null) === 'bdr' || ($r['assetType'] ?? null) === 'bdr' => 'bdr',
            ($r['subType'] ?? null) === 'etf' => str_contains($name, 'EXTERIOR') || preg_match('/\bIE\b/', $name) ? 'etf_intl' : 'etf',
            default => 'stock',
        };
    }

    /** Há token configurado? Sem token a brapi só responde PETR4, MGLU3, VALE3 e ITUB4. */
    public static function hasToken(): bool
    {
        return filled(config('services.brapi.token'));
    }

    /** Tickers que a cotação (v2/stocks/quote) responde sem token. */
    public const FREE_TICKERS = ['PETR4', 'MGLU3', 'VALE3', 'ITUB4'];

    /** Dá para pedir a cotação deste ticker? Com token, qualquer um; sem token, só os de teste. */
    public static function canQuote(string $ticker): bool
    {
        return self::hasToken() || in_array(strtoupper($ticker), self::FREE_TICKERS, true);
    }

    /**
     * Cotações com o token (gasta 1 consulta por pedido): usada para Stocks e ETFs no exterior,
     * em dólar. Tickers que a brapi não conhece ficam de fora do resultado.
     *
     * @param  array<int, string>  $tickers
     * @return array<string, array{price: int, change: float|null, name: string|null, market_time: CarbonImmutable|null}>
     */
    public static function quotes(array $tickers): array
    {
        $tickers = array_values(array_unique(array_filter($tickers)));
        $perRequest = max(1, (int) config('services.brapi.per_request', 1));
        $quotes = [];

        foreach (array_chunk($tickers, $perRequest) as $chunk) {
            $response = self::request(10)->get(self::URL, ['symbols' => implode(',', $chunk)]);

            if (! $response->successful()) {
                // 404 = nenhum ticker do pedido existe; os demais erros vão para o log.
                if ($response->status() !== 404) {
                    Log::warning('brapi: falha ao buscar cotações', ['tickers' => $chunk, 'status' => $response->status()]);
                }

                continue;
            }

            foreach ((array) $response->json('results', []) as $result) {
                $data = $result['data'] ?? null;
                $symbol = strtoupper((string) ($result['requestedSymbol'] ?? $result['symbol'] ?? ''));

                if (! $symbol || ! is_array($data) || ! is_numeric($data['regularMarketPrice'] ?? null)) {
                    continue;
                }

                $quotes[$symbol] = [
                    'price' => (int) round(((float) $data['regularMarketPrice']) * 100),
                    'change' => is_numeric($data['regularMarketChangePercent'] ?? null) ? (float) $data['regularMarketChangePercent'] : null,
                    'name' => $data['longName'] ?? $data['shortName'] ?? null,
                    'market_time' => isset($data['regularMarketTime'])
                        ? CarbonImmutable::parse($data['regularMarketTime'])->setTimezone(config('app.timezone'))
                        : null,
                ];
            }
        }

        return $quotes;
    }
}
