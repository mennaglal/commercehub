<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('currency_id')
                ->nullable()
                ->after('user_id')
                ->constrained('currencies')
                ->nullOnDelete();

            $table->string('currency_code', 3)
                ->nullable()
                ->after('currency_id');

            $table->unsignedTinyInteger('currency_decimal_places')
                ->default(2)
                ->after('currency_code');
            $table->decimal('exchange_rate_to_egp', 18, 8)
                ->nullable()
                ->after('currency_decimal_places');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['currency_id']);
            $table->dropColumn([
                'currency_id',
                'currency_code',
                'currency_decimal_places',
                'exchange_rate_to_egp',
            ]);
        });
    }
};
