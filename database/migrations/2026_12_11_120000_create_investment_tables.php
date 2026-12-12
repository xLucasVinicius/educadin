<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ativos da carteira de cada usuário (ações e FIIs, por ticker).
        Schema::create('investment_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ticker', 12);
            $table->string('type', 10); // stock | fii
            $table->string('name', 120)->nullable();
            $table->bigInteger('manual_price')->nullable(); // centavos; quando preenchido, vale no lugar da cotação
            $table->timestamp('manual_price_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'ticker']);
        });

        // Compras e vendas.
        Schema::create('investment_trades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('investment_asset_id')->constrained()->cascadeOnDelete();
            $table->string('side', 4); // buy | sell
            $table->unsignedInteger('quantity');
            $table->bigInteger('unit_price'); // centavos por cota/ação
            $table->bigInteger('fees')->default(0); // centavos (corretagem, emolumentos)
            $table->date('traded_on');
            $table->timestamps();

            $table->index(['investment_asset_id', 'traded_on']);
        });

        // Proventos: dividendos, JCP e rendimentos de FII.
        Schema::create('investment_dividends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('investment_asset_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // dividend | jcp | income
            $table->bigInteger('amount'); // centavos, total recebido
            $table->date('paid_on');
            $table->timestamps();

            $table->index(['user_id', 'paid_on']);
        });

        // Cotações de mercado (uma por ticker por dia). Não pertencem a nenhum usuário.
        Schema::create('investment_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('ticker', 12);
            $table->bigInteger('price'); // centavos
            $table->date('quoted_on');
            $table->timestamp('market_time')->nullable();
            $table->timestamps();

            $table->unique(['ticker', 'quoted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_quotes');
        Schema::dropIfExists('investment_dividends');
        Schema::dropIfExists('investment_trades');
        Schema::dropIfExists('investment_assets');
    }
};
