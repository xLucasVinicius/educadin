<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proventos automáticos (brapi): de onde veio, como foi calculado e se a pessoa mexeu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investment_dividends', function (Blueprint $table) {
            $table->string('source', 10)->default('manual')->after('kind'); // manual | brapi
            $table->string('external_key')->nullable()->after('source');
            $table->decimal('per_share', 18, 8)->nullable()->after('amount');
            $table->unsignedInteger('quantity')->nullable()->after('per_share');
            $table->date('record_date')->nullable()->after('quantity'); // data com
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();

            $table->unique(['investment_asset_id', 'external_key']);
        });
    }

    public function down(): void
    {
        Schema::table('investment_dividends', function (Blueprint $table) {
            $table->dropUnique(['investment_asset_id', 'external_key']);
            $table->dropColumn(['source', 'external_key', 'per_share', 'quantity', 'record_date', 'edited_at', 'dismissed_at']);
        });
    }
};
