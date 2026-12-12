<?php

namespace App\Enums;

/**
 * Classes de ativo da carteira, na ordem em que aparecem na tela.
 */
enum AssetType: string
{
    case Stock = 'stock';
    case Fii = 'fii';
    case Etf = 'etf';
    case EtfIntl = 'etf_intl';
    case Bdr = 'bdr';
    case StockIntl = 'stock_intl';
    case Crypto = 'crypto';
    case FixedIncome = 'fixed_income';

    public function label(): string
    {
        return match ($this) {
            self::Stock => 'Ações',
            self::Fii => 'FIIs',
            self::Etf => 'ETFs',
            self::EtfIntl => 'ETFs Intern.',
            self::Bdr => 'BDRs',
            self::StockIntl => 'Stocks',
            self::Crypto => 'Criptomoedas',
            self::FixedIncome => 'Renda Fixa',
        };
    }

    /** Cor da rosca (paleta das categorias). */
    public function color(): string
    {
        return match ($this) {
            self::Stock => '#f2a900',
            self::Fii => '#3b82f6',
            self::Etf => '#10b981',
            self::EtfIntl => '#8b5cf6',
            self::Bdr => '#f43f5e',
            self::StockIntl => '#f97316',
            self::Crypto => '#71717a',
            self::FixedIncome => '#0ea5e9',
        };
    }

    /** Ícone (Heroicons de linha) do card da classe. */
    public function icon(): string
    {
        return match ($this) {
            self::Stock => 'chart-bar',
            self::Fii => 'building-office-2',
            self::Etf => 'squares-2x2',
            self::EtfIntl => 'globe-americas',
            self::Bdr => 'globe-alt',
            self::StockIntl => 'currency-dollar',
            self::Crypto => 'cube',
            self::FixedIncome => 'banknotes',
        };
    }

    /** Negociado na B3 com código como PETR4 (cotação pelo catálogo da brapi, sem gastar cota). */
    public function isB3(): bool
    {
        return in_array($this, [self::Stock, self::Fii, self::Etf, self::Bdr], true);
    }

    /** Aceita quantidade fracionada (cripto e ativos no exterior). */
    public function fractional(): bool
    {
        return in_array($this, [self::Crypto, self::StockIntl, self::EtfIntl], true);
    }

    /** Recebe proventos automáticos pela brapi. */
    public function hasAutoDividends(): bool
    {
        return in_array($this, [self::Stock, self::Fii], true);
    }

    /** Código no formato da B3 (4 letras + 1 ou 2 números). */
    public static function isB3Ticker(string $ticker): bool
    {
        return (bool) preg_match('/^[A-Z]{4}\d{1,2}$/', $ticker);
    }

    /** Moeda do preço: ativos no exterior fora da B3 são em dólar (ex.: AAPL, VOO); IVVB11 é em real. */
    public function currencyFor(string $ticker): string
    {
        return in_array($this, [self::StockIntl, self::EtfIntl], true) && ! self::isB3Ticker($ticker) ? 'USD' : 'BRL';
    }

    /** Palpite pelo ticker: FIIs terminam em 11 (ex.: MXRF11), BDRs em 34/35/39; fora da B3, Stocks. */
    public static function guess(string $ticker): self
    {
        return match (true) {
            ! self::isB3Ticker($ticker) => self::StockIntl,
            (bool) preg_match('/(3[2-5]|39)$/', $ticker) => self::Bdr,
            str_ends_with($ticker, '11') => self::Fii,
            default => self::Stock,
        };
    }

    /** Classes que entram pelo formulário de operação (a renda fixa tem formulário próprio). */
    public static function tradable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t !== self::FixedIncome));
    }
}
