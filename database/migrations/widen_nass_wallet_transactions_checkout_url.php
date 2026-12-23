<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkout tokens, and the URL that carries them, can be longer than the
 * original string(255) columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nass_wallet_transactions', function (Blueprint $table) {
            $table->text('checkout_url')->nullable()->change();
            $table->text('wallet_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('nass_wallet_transactions', function (Blueprint $table) {
            $table->string('checkout_url')->nullable()->change();
            $table->string('wallet_token')->nullable()->change();
        });
    }
};
