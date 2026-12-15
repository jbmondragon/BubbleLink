<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders are financial records, so they must outlive the data around them:
 * - unit_price stores the price per load agreed when the order was placed
 * - deleting a customer clears customer_id instead of deleting their orders
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('unit_price', 10, 2)->nullable()->after('number_of_loads');
            $table->dropForeign(['customer_id']);
        });

        // Totals have always been price x loads, with one load assumed until the shop records it.
        DB::table('orders')->update([
            'unit_price' => DB::raw('ROUND(total_price * 1.0 / COALESCE(NULLIF(number_of_loads, 0), 1), 2)'),
        ]);

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('unit_price', 10, 2)->nullable(false)->change();
            $table->unsignedInteger('customer_id')->nullable()->change();
            $table->foreign('customer_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // customer_id stays nullable: making it required again would mean deleting orders.
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('unit_price');
            $table->foreign('customer_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
