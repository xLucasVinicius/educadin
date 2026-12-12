<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Classes novas: ETFs, BDRs, Stocks (em dólar), cripto (quantidade fracionada) e renda fixa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investment_assets', function (Blueprint $table) {
            $table->string('ticker', 20)->change();
            $table->string('type', 20)->change();
            $table->string('currency', 3)->default('BRL')->after('type');
            // Renda fixa: tipo do título, indexador, taxa (% do CDI ou % a.a.), vencimento e isenção de IR.
            $table->string('fi_kind', 20)->nullable();
            $table->string('fi_index', 10)->nullable(); // cdi | pre | ipca | selic
            $table->decimal('fi_rate', 10, 4)->nullable();
            $table->date('maturity_on')->nullable();
            $table->boolean('tax_exempt')->default(false);
        });

        Schema::table('investment_trades', function (Blueprint $table) {
            // Até 8 casas (cripto). Ações e FIIs continuam inteiras.
            $table->decimal('quantity', 24, 8)->change();
            // Dólar (R$ por US$) no dia da operação, para ativos em dólar.
            $table->decimal('fx_rate', 12, 6)->nullable()->after('fees');
        });

        Schema::table('investment_quotes', function (Blueprint $table) {
            $table->string('ticker', 20)->change();
            $table->decimal('change_pct', 10, 4)->nullable()->after('price'); // variação do dia, em %
        });

        Schema::table('investment_dividends', function (Blueprint $table) {
            $table->decimal('quantity', 24, 8)->nullable()->change();
        });

        // Séries do mercado guardadas por dia: selic (% a.a.), ipca (% em 12 meses) e usd (R$ por US$).
        Schema::create('investment_rates', function (Blueprint $table) {
            $table->id();
            $table->string('series', 10);
            $table->date('on');
            $table->decimal('value', 14, 6);
            $table->timestamps();

            $table->unique(['series', 'on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_rates');

        Schema::table('investment_quotes', fn (Blueprint $table) => $table->dropColumn('change_pct'));
        Schema::table('investment_trades', fn (Blueprint $table) => $table->dropColumn('fx_rate'));
        Schema::table('investment_assets', fn (Blueprint $table) => $table->dropColumn(['currency', 'fi_kind', 'fi_index', 'fi_rate', 'maturity_on', 'tax_exempt']));
    }
};
