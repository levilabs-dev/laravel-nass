<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hosted payment URLs can be longer than the original string(255) column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nass_gateway_payments', function (Blueprint $table) {
            $table->text('payment_url')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('nass_gateway_payments', function (Blueprint $table) {
            $table->string('payment_url')->nullable()->change();
        });
    }
};
