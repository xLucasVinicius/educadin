<?php

namespace App\Concerns;

use App\Enums\AssetType;
use App\Enums\DividendKind;
use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentQuote;
use App\Models\InvestmentTrade;
use App\Support\Brapi;
use App\Support\DividendSync;
use App\Support\FixedIncome;
use App\Support\MarketRates;
use App\Support\PlanLimits;
use App\Support\Portfolio;
use App\Support\Qty;
use App\Support\QuoteUpdater;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Formulários de operação (compra/venda), de renda fixa e de provento, usados na Carteira e na tela do ativo.
 */
trait ManagesInvestments
{
    use ParsesMoney;

    public string $tradeTicker = '';

    /** @var array<int, array{symbol: string, name: string|null, type: string, price: int|null, own: bool}> */
    public array $tickerOptions = [];

    /** Nome do ativo vindo da busca, usado ao criar o ativo. */
    public string $tradeAssetName = '';

    public string $tradeType = 'stock';

    public string $tradeSide = 'buy';

    public string $tradeQuantity = '';

    public string $tradePrice = '0,00';

    public string $tradeFees = '0,00';

    public string $tradeDate = '';

    /** Dólar do dia da operação (R$ por US$), para ativos em dólar. Ex.: "5,7401". */
    public string $tradeFx = '';

    /** A pessoa mexeu no câmbio: mudar a data não troca mais o valor. */
    public bool $tradeFxTyped = false;

    // Renda fixa: título (nome, tipo, indexador, taxa, vencimento, isenção) e a primeira aplicação.
    public ?int $editingFixedId = null;

    public string $fiName = '';

    public string $fiKind = 'cdb';

    public string $fiIndex = 'cdi';

    public string $fiRate = '';

    public string $fiAmount = '0,00';

    public string $fiDate = '';

    public string $fiMaturity = '';

    public bool $fiExempt = false;

    // Aplicação a mais ou resgate de um título que já existe.
    public ?int $fixedTradeAssetId = null;

    public string $fixedSide = 'buy';

    public string $fixedAmount = '0,00';

    public string $fixedDate = '';

    public string $dividendAsset = '';

    public string $dividendKind = 'dividend';

    public string $dividendAmount = '0,00';

    public string $dividendDate = '';

    /** Operação sendo editada (null = criando uma nova). */
    public ?int $editingTradeId = null;

    /** Provento sendo editado (null = criando um novo). */
    public ?int $editingDividendId = null;

    public function openTrade(?string $ticker = null, string $side = 'buy'): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->resetValidation();
        $this->editingTradeId = null;
        $this->tradeTicker = $ticker ?? '';
        $this->tickerOptions = [];
        $this->tradeAssetName = '';
        $this->tradeSide = $side === 'sell' ? 'sell' : 'buy';
        $this->tradeType = $ticker ? $this->typeFor($ticker) : 'stock';
        $this->tradeQuantity = '';
        $this->tradePrice = $this->tradeFees = '0,00';
        $this->tradeDate = now()->toDateString();
        $this->tradeFx = '';
        $this->tradeFxTyped = false;

        if ($ticker) {
            $this->fillSuggestedPrice(InvestmentAsset::normalizeTicker($ticker), fetch: true);
            $this->fillFx();
        }

        Flux::modal('trade-form')->show();
    }

    /**
     * Como o formulário de operação se comporta para a classe e o ticker escolhidos.
     *
     * @return array{usd: bool, fractional: bool, crypto: bool, price_label: string, placeholder: string}
     */
    public function tradeMeta(): array
    {
        $type = AssetType::tryFrom($this->tradeType) ?? AssetType::Stock;
        $usd = $type->currencyFor(InvestmentAsset::normalizeTicker($this->tradeTicker)) === 'USD';

        return [
            'usd' => $usd,
            'fractional' => $type->fractional(),
            'crypto' => $type === AssetType::Crypto,
            'price_label' => match (true) {
                $usd => 'Preço (US$)',
                $type === AssetType::Crypto => 'Preço por unidade',
                default => 'Preço por cota',
            },
            'placeholder' => match ($type) {
                AssetType::Crypto => 'BTC',
                AssetType::StockIntl => 'AAPL',
                AssetType::EtfIntl => 'IVVB11 ou VOO',
                AssetType::Etf => 'BOVA11',
                AssetType::Bdr => 'AAPL34',
                AssetType::Fii => 'MXRF11',
                default => 'PETR4',
            },
        ];
    }

    /** Trocar a classe refaz as sugestões (cripto e Stocks têm listas próprias) e o câmbio. */
    public function updatedTradeType(): void
    {
        if ($this->editingTradeId || ! AssetType::tryFrom($this->tradeType)) {
            return;
        }

        $this->tickerOptions = $this->tickerOptionsFor(InvestmentAsset::normalizeTicker($this->tradeTicker));
        $this->fillFx();
    }

    public function updatedTradeDate(): void
    {
        $this->fillFx();
    }

    public function updatedTradeFx(): void
    {
        $this->tradeFxTyped = true;
    }

    /** Ao sair do campo do ticker: cripto e ativos em dólar buscam o preço (gasta 1 consulta da brapi). */
    public function lookupTicker(): void
    {
        if ($this->denyWithoutInvestments() || $this->editingTradeId) {
            return;
        }

        $ticker = InvestmentAsset::normalizeTicker($this->tradeTicker);
        $type = AssetType::tryFrom($this->tradeType);

        if ($ticker !== '' && $type && ! $type->isB3() && $this->validTicker($ticker, $type)) {
            $this->fillSuggestedPrice($ticker, fetch: true);
            $this->fillFx();
        }
    }

    /** Preenche o dólar do dia (ativos em dólar), sem trocar o que a pessoa digitou. */
    protected function fillFx(): void
    {
        if (! $this->tradeMeta()['usd']) {
            $this->tradeFx = '';

            return;
        }

        if ($this->tradeFxTyped && $this->tradeFx !== '') {
            return;
        }

        if (! MarketRates::has(MarketRates::USD) && Brapi::hasToken()) {
            rescue(function () {
                $usd = Brapi::usdBrl();
                MarketRates::store(MarketRates::USD, $usd['date'], $usd['rate']);
            }, report: false);
        }

        $this->tradeFx = number_format(MarketRates::usd($this->tradeDate ?: null), 4, ',', '.');
    }

    /** O código vale para a classe? B3: PETR4; Stocks: AAPL, BRK.B; cripto: BTC. */
    protected function validTicker(string $ticker, AssetType $type): bool
    {
        return match (true) {
            $type === AssetType::Crypto => (bool) preg_match('/^[A-Z0-9]{2,10}$/', $ticker),
            $type === AssetType::StockIntl => (bool) preg_match('/^[A-Z][A-Z0-9.\-]{0,9}$/', $ticker) && ! AssetType::isB3Ticker($ticker),
            $type === AssetType::EtfIntl => AssetType::isB3Ticker($ticker) || (bool) preg_match('/^[A-Z][A-Z0-9.\-]{0,9}$/', $ticker),
            default => AssetType::isB3Ticker($ticker),
        };
    }

    /** Ao digitar o ticker, mostra sugestões e já sugere o tipo (FIIs terminam em 11) e o preço. */
    public function updatedTradeTicker(string $value): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        if ($this->editingTradeId) {
            return;
        }

        $ticker = InvestmentAsset::normalizeTicker($value);
        $this->tickerOptions = $this->tickerOptionsFor($ticker);
        $this->tradeAssetName = '';

        $current = AssetType::tryFrom($this->tradeType);

        // Cripto e Stocks: a classe fica a escolhida; o preço vem ao sair do campo (lookupTicker).
        if ($current === AssetType::Crypto || $current === AssetType::StockIntl) {
            return;
        }

        if (strlen($ticker) >= 5 && AssetType::isB3Ticker($ticker)) {
            $match = collect($this->tickerOptions)->firstWhere('symbol', $ticker);
            $this->tradeType = $this->typeFor($ticker, $match['type'] ?? null);
            $this->tradeAssetName = (string) ($match['name'] ?? '');
            $this->fillSuggestedPrice($ticker);
        }
    }

    /** Escolha de uma sugestão da lista do ticker: preenche ticker, classe, nome e preço. */
    public function pickTicker(string $symbol): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $symbol = InvestmentAsset::normalizeTicker($symbol);

        if (! preg_match('/^[A-Z0-9.\-]{1,10}$/', $symbol)) {
            return;
        }

        $option = collect($this->tickerOptions)->firstWhere('symbol', $symbol)
            ?? collect(Brapi::searchTickers($symbol))->firstWhere('symbol', $symbol);

        $this->tradeTicker = $symbol;
        $this->tickerOptions = [];
        $this->tradeType = $this->typeFor($symbol, $option['type'] ?? null);
        $this->tradeAssetName = (string) ($option['name'] ?? '');

        // B3: o último preço (consultado na hora, sem token; senão o do catálogo) vira a cotação do dia, se ainda não houver uma.
        if (AssetType::isB3Ticker($symbol) && $this->tradeType !== AssetType::Crypto->value) {
            if (! InvestmentQuote::where('ticker', $symbol)->whereDate('quoted_on', today())->exists()) {
                $quote = Brapi::lastQuote($symbol);

                if ($price = $quote['price'] ?? ($option['price'] ?? null)) {
                    InvestmentQuote::create(['ticker' => $symbol, 'price' => $price, 'change_pct' => $quote['change'] ?? null, 'quoted_on' => today()->toDateString()]);
                }
            }
        }

        $this->fillSuggestedPrice($symbol, fetch: true);
        $this->fillFx();
    }

    /**
     * Ativos da carteira e da B3 (catálogo da brapi) que começam com o texto, juntos em ordem alfabética.
     *
     * @return array<int, array{symbol: string, name: string|null, type: string, price: int|null, own: bool}>
     */
    protected function tickerOptionsFor(string $term): array
    {
        if ($term === '') {
            return [];
        }

        $class = AssetType::tryFrom($this->tradeType);

        $own = Auth::user()->investmentAssets()
            ->where('type', '!=', AssetType::FixedIncome->value)
            ->where('ticker', 'like', $term.'%')
            ->orderBy('ticker')
            ->limit(8)
            ->get(['ticker', 'name', 'type'])
            ->map(fn ($a) => ['symbol' => $a->ticker, 'name' => $a->name, 'type' => $a->type->value, 'price' => null, 'own' => true]);

        // Cripto: lista de moedas da brapi; Stocks: só o que a pessoa já tem; o resto: catálogo da B3.
        $listed = match ($class) {
            AssetType::Crypto => collect(Brapi::cryptoCoins())
                ->filter(fn ($c) => str_starts_with($c, $term))
                ->sort()
                ->take(8)
                ->map(fn ($c) => ['symbol' => $c, 'name' => 'Criptomoeda', 'type' => 'crypto', 'price' => null, 'change' => null, 'own' => false]),
            AssetType::StockIntl => collect(),
            default => collect(Brapi::searchTickers($term))->map(fn ($o) => [...$o, 'own' => false]),
        };

        if ($class === AssetType::Crypto || $class === AssetType::StockIntl) {
            $own = $own->filter(fn ($o) => $o['type'] === $class->value)->values();
        }

        // O ativo do usuário aproveita o nome e o preço da busca, se vierem.
        $own = $own->map(function ($o) use ($listed) {
            $found = $listed->firstWhere('symbol', $o['symbol']);

            return [...$o, 'name' => $o['name'] ?? $found['name'] ?? null, 'price' => $found['price'] ?? null];
        });

        // Tudo junto, em ordem alfabética pelo ticker.
        return $own->concat($listed)->unique('symbol')->sortBy('symbol')->take(8)->values()->all();
    }

    /**
     * Preço sugerido para a operação (na moeda do ativo): cotação manual, cotação guardada,
     * brapi (B3 sem gastar cota; cripto e dólar só com $fetch e token) ou a última operação.
     */
    protected function suggestedPrice(string $ticker, bool $fetch = false): ?int
    {
        $type = AssetType::tryFrom($this->tradeType) ?? AssetType::Stock;

        if (! $this->validTicker($ticker, $type)) {
            return null;
        }

        $asset = Auth::user()->investmentAssets()->where('ticker', $ticker)->first();

        if ($asset?->manual_price) {
            return $asset->manual_price;
        }

        $stored = fn () => InvestmentQuote::where('ticker', $ticker)->orderByDesc('quoted_on')->value('price');

        if ($price = $stored()) {
            return (int) $price;
        }

        $b3 = $type->currencyFor($ticker) === 'BRL' && $type !== AssetType::Crypto;

        if ($b3 || ($fetch && Brapi::hasToken())) {
            rescue(fn () => QuoteUpdater::run([$ticker]), report: false);

            if ($price = $stored()) {
                return (int) $price;
            }
        }

        // B3: último preço da busca pública da brapi; senão o do catálogo do dia.
        if ($b3 && ($price = Brapi::lastPrice($ticker) ?? collect(Brapi::searchTickers($ticker))->firstWhere('symbol', $ticker)['price'] ?? null)) {
            return $price;
        }

        return $asset?->trades()->orderByDesc('traded_on')->orderByDesc('id')->value('unit_price');
    }

    /** Preenche o preço só se a pessoa ainda não digitou nenhum. */
    protected function fillSuggestedPrice(string $ticker, bool $fetch = false): void
    {
        $typed = preg_match($this->moneyPattern(allowNegative: false), $this->tradePrice) ? $this->parseAmountToCents($this->tradePrice) : 0;

        if ($typed === 0 && ($price = $this->suggestedPrice($ticker, $fetch))) {
            $this->tradePrice = number_format($price / 100, 2, ',', '.');
        }
    }

    /** Tipo do ativo que o usuário já tem; senão a classe da brapi; senão o palpite pelo ticker. */
    protected function typeFor(string $ticker, ?string $listedType = null): string
    {
        $existing = Auth::user()->investmentAssets()->where('ticker', InvestmentAsset::normalizeTicker($ticker))->first();

        return $existing?->type->value
            ?? AssetType::tryFrom((string) $listedType)?->value
            ?? AssetType::guess(InvestmentAsset::normalizeTicker($ticker))->value;
    }

    /** Abre o formulário de operação preenchido com uma operação do próprio usuário. */
    public function editTrade(int $id): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $trade = $this->editableTrades()->with('asset')->findOrFail($id);

        if ($trade->asset->isFixedIncome()) {
            $this->editFixedTrade($trade);

            return;
        }

        $this->resetValidation();
        $this->editingTradeId = $trade->id;
        $this->tickerOptions = [];
        $this->tradeAssetName = '';
        $this->tradeTicker = $trade->asset->ticker;
        $this->tradeType = $trade->asset->type->value;
        $this->tradeSide = $trade->side->value;
        $this->tradeQuantity = Qty::format($trade->quantity);
        $this->tradePrice = number_format($trade->unit_price / 100, 2, ',', '.');
        $this->tradeFees = number_format($trade->fees / 100, 2, ',', '.');
        $this->tradeDate = $trade->traded_on->toDateString();
        $this->tradeFx = $trade->fx_rate ? number_format($trade->fx_rate, 4, ',', '.') : '';
        $this->tradeFxTyped = true;

        Flux::modal('trade-form')->show();
    }

    /** Abre o formulário de provento preenchido com um provento do próprio usuário. */
    public function editDividend(int $id): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $dividend = $this->editableDividends()->findOrFail($id);

        $this->resetValidation();
        $this->editingDividendId = $dividend->id;
        $this->dividendAsset = (string) $dividend->investment_asset_id;
        $this->dividendKind = $dividend->kind->value;
        $this->dividendAmount = number_format($dividend->amount / 100, 2, ',', '.');
        $this->dividendDate = $dividend->paid_on->toDateString();

        Flux::modal('dividend-form')->show();
    }

    /** Operações que esta tela pode editar (a tela do ativo restringe ao próprio ativo). */
    protected function editableTrades(): Builder|HasMany
    {
        return InvestmentTrade::query()->where('user_id', Auth::id());
    }

    /** Proventos que esta tela pode editar (a tela do ativo restringe ao próprio ativo). */
    protected function editableDividends(): Builder|HasMany
    {
        return InvestmentDividend::query()->where('user_id', Auth::id())->visible();
    }

    public function saveTrade(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $editing = $this->editingTradeId ? $this->editableTrades()->with('asset')->findOrFail($this->editingTradeId) : null;

        // Na edição, ticker e classe não mudam.
        if ($editing) {
            $this->tradeTicker = $editing->asset->ticker;
            $this->tradeType = $editing->asset->type->value;
        }

        $this->tradeTicker = InvestmentAsset::normalizeTicker($this->tradeTicker);
        $this->tradeQuantity = trim($this->tradeQuantity);
        $type = AssetType::tryFrom($this->tradeType);
        $meta = $this->tradeMeta();

        $this->validate([
            'tradeTicker' => ['required', function (string $attribute, mixed $value, \Closure $fail) use ($type) {
                if ($type && ! $this->validTicker((string) $value, $type)) {
                    $fail(match ($type) {
                        AssetType::Crypto => 'Use o código da moeda, como BTC ou ETH.',
                        AssetType::StockIntl => 'Use o código da bolsa americana, como AAPL ou VOO. Para BDR (AAPL34), escolha a classe BDRs.',
                        AssetType::EtfIntl => 'Use o código do ETF, como IVVB11 (B3) ou VOO (EUA).',
                        default => 'Use o código da B3, como PETR4 ou MXRF11. Para ações dos EUA, escolha a classe Stocks.',
                    });
                }
            }],
            'tradeType' => ['required', Rule::enum(AssetType::class)->only(AssetType::tradable())],
            'tradeSide' => ['required', Rule::enum(TradeSide::class)],
            'tradeQuantity' => ['required', function (string $attribute, mixed $value, \Closure $fail) use ($meta) {
                $quantity = $meta['fractional'] ? Qty::parse((string) $value) : (preg_match('/^\d+$/', (string) $value) ? (float) $value : null);

                if ($quantity === null) {
                    $fail($meta['fractional'] ? 'Digite a quantidade, como 0,0035 ou 10.' : 'A quantidade precisa ser um número inteiro.');
                } elseif ($quantity <= 0 || $quantity > 100000000) {
                    $fail('A quantidade precisa ser maior que zero.');
                }
            }],
            'tradePrice' => ['bail', 'required', 'regex:'.$this->moneyPattern(allowNegative: false), $this->positiveMoney('preço')],
            'tradeFees' => ['required', 'regex:'.$this->moneyPattern(allowNegative: false)],
            'tradeDate' => ['required', 'date', 'before_or_equal:today'],
            'tradeFx' => $meta['usd'] ? ['required', 'regex:/^\d{1,3}([.,]\d{1,6})?$/', function (string $attribute, mixed $value, \Closure $fail) {
                if ($this->parseFx((string) $value) <= 0) {
                    $fail('O dólar precisa ser maior que zero.');
                }
            }] : ['nullable'],
        ], [
            'tradeDate.before_or_equal' => 'A data não pode ser no futuro.',
            'tradeFx.regex' => 'Digite o dólar do dia, como 5,7401.',
        ], [
            'tradeTicker' => 'ticker', 'tradeQuantity' => 'quantidade', 'tradePrice' => 'preço', 'tradeFees' => 'taxas', 'tradeDate' => 'data', 'tradeFx' => 'dólar',
        ]);

        $user = Auth::user();
        $quantity = Qty::norm($meta['fractional'] ? Qty::parse($this->tradeQuantity) : (int) $this->tradeQuantity);
        $fx = $meta['usd'] ? $this->parseFx($this->tradeFx) : null;

        if ($editing) {
            $editing->fill([
                'side' => TradeSide::from($this->tradeSide),
                'quantity' => $quantity,
                'unit_price' => $this->parseAmountToCents($this->tradePrice),
                'fees' => $this->parseAmountToCents($this->tradeFees),
                'fx_rate' => $editing->asset->isUsd() ? $fx : null,
                'traded_on' => $this->tradeDate,
            ]);

            // Refaz o histórico com a operação alterada no lugar da antiga.
            try {
                Portfolio::replay($editing->asset->trades()->whereKeyNot($editing->id)->get()->push($editing));
            } catch (\DomainException $e) {
                $this->addError('tradeQuantity', $e->getMessage());

                return;
            }

            $editing->save();
            $this->editingTradeId = null;
            $this->syncDividendsFor($editing->asset->ticker);

            Flux::modal('trade-form')->close();
            Flux::toast(variant: 'success', text: 'Operação atualizada.');
            $this->afterInvestmentChange();

            return;
        }

        $asset = $user->investmentAssets()->firstOrNew(['ticker' => $this->tradeTicker]);
        $isNew = ! $asset->exists;

        if ($isNew) {
            $asset->type = AssetType::from($this->tradeType);
            $asset->currency = $asset->type->currencyFor($this->tradeTicker);
            $asset->name = filled($this->tradeAssetName) && $this->tradeAssetName !== 'Criptomoeda' ? mb_substr($this->tradeAssetName, 0, 120) : null;
        } elseif ($asset->isFixedIncome()) {
            $this->addError('tradeTicker', 'Esse código é de um título de renda fixa.');

            return;
        }

        $trade = new InvestmentTrade([
            'user_id' => $user->id,
            'side' => TradeSide::from($this->tradeSide),
            'quantity' => $quantity,
            'unit_price' => $this->parseAmountToCents($this->tradePrice),
            'fees' => $this->parseAmountToCents($this->tradeFees),
            'fx_rate' => $asset->isUsd() ? ($fx ?? MarketRates::usd($this->tradeDate)) : null,
            'traded_on' => $this->tradeDate,
        ]);

        $trades = $isNew ? collect() : $asset->trades()->get();

        try {
            Portfolio::replay($trades->push($trade));
        } catch (\DomainException $e) {
            $this->addError('tradeQuantity', $e->getMessage());

            return;
        }

        DB::transaction(function () use ($asset, $trade) {
            $asset->save();
            $asset->trades()->save($trade);
        });

        // Primeira cotação do ativo novo, sem esperar a tarefa agendada. O nome normalmente já vem da busca;
        // se não veio, a mesma chamada da cotação preenche.
        if ($isNew && ($asset->type->isB3() || $asset->currency === 'BRL' || Brapi::hasToken()) && ($asset->name === null || ! InvestmentQuote::where('ticker', $asset->ticker)->exists())) {
            rescue(fn () => QuoteUpdater::run([$asset->ticker]), report: false);
        }

        $this->syncDividendsFor($asset->ticker);

        Flux::modal('trade-form')->close();
        Flux::toast(variant: 'success', text: $trade->side === TradeSide::Buy ? 'Compra registrada.' : 'Venda registrada.');
        $this->afterInvestmentChange();
    }

    /** Lê o câmbio digitado ("5,7401" ou "5.7401"). */
    protected function parseFx(string $value): float
    {
        return (float) str_replace(',', '.', trim($value));
    }

    /** Taxa digitada ("110", "12,5"). */
    protected function parseRate(string $value): ?float
    {
        $value = trim($value);

        return preg_match('/^\d{1,4}([.,]\d{1,4})?$/', $value) ? (float) str_replace(',', '.', $value) : null;
    }

    /** Formulário de um título de renda fixa novo (ou edição do título, sem mexer nas aplicações). */
    public function openFixed(?int $assetId = null): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->resetValidation();
        $asset = $assetId ? Auth::user()->investmentAssets()->where('type', AssetType::FixedIncome->value)->findOrFail($assetId) : null;

        $this->editingFixedId = $asset?->id;
        $this->fiName = (string) ($asset?->name ?? '');
        $this->fiKind = $asset?->fi_kind ?? 'cdb';
        $this->fiIndex = $asset?->fi_index ?? 'cdi';
        $this->fiRate = $asset ? rtrim(rtrim(number_format((float) $asset->fi_rate, 4, ',', ''), '0'), ',') : '';
        $this->fiAmount = '0,00';
        $this->fiDate = now()->toDateString();
        $this->fiMaturity = $asset?->maturity_on?->toDateString() ?? '';
        $this->fiExempt = (bool) ($asset?->tax_exempt ?? false);

        Flux::modal('fixed-form')->show();
    }

    /** LCI e LCA são isentas; os títulos do Tesouro já sugerem o indexador. */
    public function updatedFiKind(): void
    {
        $this->fiExempt = in_array($this->fiKind, FixedIncome::EXEMPT_KINDS, true);

        if (isset(FixedIncome::DEFAULT_INDEX[$this->fiKind])) {
            $this->fiIndex = FixedIncome::DEFAULT_INDEX[$this->fiKind];
        }
    }

    public function saveFixed(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $editing = $this->editingFixedId
            ? Auth::user()->investmentAssets()->where('type', AssetType::FixedIncome->value)->findOrFail($this->editingFixedId)
            : null;

        $this->validate([
            'fiName' => ['required', 'string', 'max:120'],
            'fiKind' => ['required', Rule::in(array_keys(FixedIncome::KINDS))],
            'fiIndex' => ['required', Rule::in(array_keys(FixedIncome::INDEXES))],
            'fiRate' => ['required', function (string $attribute, mixed $value, \Closure $fail) {
                $rate = $this->parseRate((string) $value);

                if ($rate === null || ($this->fiIndex === 'cdi' && $rate <= 0)) {
                    $fail('Digite a taxa, como 110 (% do CDI) ou 12,5 (% ao ano).');
                }
            }],
            'fiAmount' => $editing ? ['nullable'] : ['bail', 'required', 'regex:'.$this->moneyPattern(allowNegative: false), $this->positiveMoney('valor')],
            'fiDate' => $editing ? ['nullable'] : ['required', 'date', 'before_or_equal:today'],
            'fiMaturity' => ['nullable', 'date', ...($editing ? [] : ['after:fiDate'])],
        ], [
            'fiDate.before_or_equal' => 'A data não pode ser no futuro.',
            'fiMaturity.after' => 'O vencimento precisa ser depois da aplicação.',
        ], [
            'fiName' => 'nome', 'fiRate' => 'taxa', 'fiAmount' => 'valor aplicado', 'fiDate' => 'data da aplicação', 'fiMaturity' => 'vencimento',
        ]);

        $data = [
            'name' => mb_substr(trim($this->fiName), 0, 120),
            'fi_kind' => $this->fiKind,
            'fi_index' => $this->fiIndex,
            'fi_rate' => $this->parseRate($this->fiRate),
            'maturity_on' => $this->fiMaturity ?: null,
            'tax_exempt' => $this->fiExempt,
        ];

        if ($editing) {
            $editing->update($data);
            FixedIncome::flush();
            $this->editingFixedId = null;

            Flux::modal('fixed-form')->close();
            Flux::toast(variant: 'success', text: 'Título atualizado.');
            $this->afterInvestmentChange();

            return;
        }

        DB::transaction(function () use ($data) {
            $asset = Auth::user()->investmentAssets()->create([
                ...$data,
                'ticker' => $this->newFixedTicker(),
                'type' => AssetType::FixedIncome,
                'currency' => 'BRL',
            ]);

            $asset->trades()->create([
                'user_id' => Auth::id(),
                'side' => TradeSide::Buy,
                'quantity' => 1,
                'unit_price' => $this->parseAmountToCents($this->fiAmount),
                'fees' => 0,
                'traded_on' => $this->fiDate,
            ]);
        });

        Flux::modal('fixed-form')->close();
        Flux::toast(variant: 'success', text: 'Renda fixa registrada.');
        $this->afterInvestmentChange();
    }

    /** Código interno do título (a renda fixa não tem ticker de bolsa). */
    protected function newFixedTicker(): string
    {
        do {
            $ticker = 'RF-'.strtoupper(Str::random(8));
        } while (InvestmentAsset::where('ticker', $ticker)->exists());

        return $ticker;
    }

    /** Aplicação a mais ou resgate (total ou parcial) de um título. */
    public function openFixedTrade(int $assetId, string $side = 'buy'): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $asset = Auth::user()->investmentAssets()->where('type', AssetType::FixedIncome->value)->findOrFail($assetId);

        $this->resetValidation();
        $this->editingTradeId = null;
        $this->fixedTradeAssetId = $asset->id;
        $this->fixedSide = $side === 'sell' ? 'sell' : 'buy';
        $this->fixedAmount = '0,00';
        $this->fixedDate = now()->toDateString();

        Flux::modal('fixed-trade-form')->show();
    }

    protected function editFixedTrade(InvestmentTrade $trade): void
    {
        $this->resetValidation();
        $this->editingTradeId = $trade->id;
        $this->fixedTradeAssetId = $trade->investment_asset_id;
        $this->fixedSide = $trade->side->value;
        $this->fixedAmount = number_format($trade->unit_price / 100, 2, ',', '.');
        $this->fixedDate = $trade->traded_on->toDateString();

        Flux::modal('fixed-trade-form')->show();
    }

    /** Resgate total: preenche com o saldo bruto do dia. */
    public function fillFullRedemption(): void
    {
        $asset = Auth::user()->investmentAssets()->where('type', AssetType::FixedIncome->value)->find($this->fixedTradeAssetId);

        if ($asset) {
            $trades = $asset->trades()->when($this->editingTradeId, fn ($q) => $q->whereKeyNot($this->editingTradeId))->get();
            $value = FixedIncome::state($asset, CarbonImmutable::parse($this->fixedDate ?: today()), $trades)['value'];
            $this->fixedAmount = number_format($value / 100, 2, ',', '.');
        }
    }

    public function saveFixedTrade(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $asset = Auth::user()->investmentAssets()->where('type', AssetType::FixedIncome->value)->findOrFail($this->fixedTradeAssetId);
        $editing = $this->editingTradeId ? $asset->trades()->findOrFail($this->editingTradeId) : null;

        $this->validate([
            'fixedSide' => ['required', Rule::enum(TradeSide::class)],
            'fixedAmount' => ['bail', 'required', 'regex:'.$this->moneyPattern(allowNegative: false), $this->positiveMoney('valor')],
            'fixedDate' => ['required', 'date', 'before_or_equal:today'],
        ], ['fixedDate.before_or_equal' => 'A data não pode ser no futuro.'], ['fixedAmount' => 'valor', 'fixedDate' => 'data']);

        $trade = $editing ?? new InvestmentTrade(['user_id' => Auth::id(), 'quantity' => 1, 'fees' => 0]);
        $trade->fill([
            'side' => TradeSide::from($this->fixedSide),
            'unit_price' => $this->parseAmountToCents($this->fixedAmount),
            'traded_on' => $this->fixedDate,
        ]);

        $others = $asset->trades()->when($editing, fn ($q) => $q->whereKeyNot($editing->id))->get();

        try {
            FixedIncome::flush();
            FixedIncome::state($asset, trades: $others->push($trade));
        } catch (\DomainException $e) {
            $this->addError('fixedAmount', $e->getMessage());

            return;
        }

        $asset->trades()->save($trade);
        FixedIncome::flush();
        $this->editingTradeId = null;

        Flux::modal('fixed-trade-form')->close();
        Flux::toast(variant: 'success', text: $editing ? 'Operação atualizada.' : ($trade->side === TradeSide::Buy ? 'Aplicação registrada.' : 'Resgate registrado.'));
        $this->afterInvestmentChange();
    }

    public function openDividend(?int $assetId = null): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->resetValidation();
        $this->editingDividendId = null;
        $asset = $assetId ? Auth::user()->investmentAssets()->find($assetId) : null;
        $this->dividendAsset = $asset ? (string) $asset->id : '';
        $this->dividendKind = $asset?->type === AssetType::Fii ? 'income' : 'dividend';
        $this->dividendAmount = '0,00';
        $this->dividendDate = now()->toDateString();

        Flux::modal('dividend-form')->show();
    }

    public function saveDividend(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $editing = $this->editingDividendId ? $this->editableDividends()->findOrFail($this->editingDividendId) : null;

        $this->validate([
            'dividendAsset' => ['required', Rule::exists('investment_assets', 'id')->where('user_id', Auth::id())],
            'dividendKind' => ['required', Rule::enum(DividendKind::class)],
            'dividendAmount' => ['bail', 'required', 'regex:'.$this->moneyPattern(allowNegative: false), $this->positiveMoney('valor')],
            // Um automático "a receber" pode ter data de pagamento no futuro.
            'dividendDate' => ['required', 'date', ...($editing?->isAutomatic() ? [] : ['before_or_equal:today'])],
        ], [
            'dividendDate.before_or_equal' => 'A data não pode ser no futuro.',
        ], [
            'dividendAsset' => 'ativo', 'dividendAmount' => 'valor', 'dividendDate' => 'data',
        ]);

        $data = [
            'investment_asset_id' => (int) $this->dividendAsset,
            'kind' => $this->dividendKind,
            'amount' => $this->parseAmountToCents($this->dividendAmount),
            'paid_on' => $this->dividendDate,
        ];

        if ($editing) {
            // Automático editado pela pessoa: a sincronização não mexe mais nele.
            $editing->update([...$data, 'edited_at' => $editing->isAutomatic() ? now() : $editing->edited_at]);
            $this->editingDividendId = null;
            $message = 'Provento atualizado.';
        } else {
            InvestmentDividend::create(['user_id' => Auth::id(), ...$data]);
            $message = 'Provento registrado.';
        }

        Flux::modal('dividend-form')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->afterInvestmentChange();
    }

    /** O usuário tem Investimentos no plano atual? */
    protected function hasInvestmentsAccess(): bool
    {
        return PlanLimits::hasInvestments(Auth::user());
    }

    /** Recusa a ação (com aviso) se o plano não tiver Investimentos. Proteção no servidor, não só na tela. */
    protected function denyWithoutInvestments(): bool
    {
        if ($this->hasInvestmentsAccess()) {
            return false;
        }

        Flux::toast(variant: 'danger', text: 'Investimentos é um recurso do Premium.');

        return true;
    }

    /** Recalcula os proventos automáticos de um ticker depois de mudar as operações (erros não atrapalham). */
    protected function syncDividendsFor(string $ticker): void
    {
        rescue(fn () => DividendSync::run([$ticker]), report: false);
    }

    protected function positiveMoney(string $label): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($label): void {
            if ($this->parseAmountToCents((string) $value) <= 0) {
                $fail("O {$label} precisa ser maior que zero.");
            }
        };
    }

    /** Cada página limpa os próprios dados calculados depois de salvar. */
    protected function afterInvestmentChange(): void {}
}
