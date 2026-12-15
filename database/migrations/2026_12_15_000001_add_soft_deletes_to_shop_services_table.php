<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps removed shop services so the orders that reference them survive.
 *
 * Re-adding a removed service creates a new row, which keeps the old price
 * attached to old orders, so (shop_id, service_id) can no longer be unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_services', function (Blueprint $table) {
            $table->softDeletes();
            // Added before the unique index is dropped: MySQL needs an index for the shop_id foreign key.
            $table->index(['shop_id', 'service_id']);
            $table->dropUnique(['shop_id', 'service_id']);
        });
    }

    public function down(): void
    {
        // Merge repeated rows into the newest one, moving orders first so none are cascade-deleted.
        $duplicates = DB::table('shop_services')
            ->select('shop_id', 'service_id', DB::raw('MAX(id) as keep_id'))
            ->groupBy('shop_id', 'service_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $oldIds = DB::table('shop_services')
                ->where('shop_id', $duplicate->shop_id)
                ->where('service_id', $duplicate->service_id)
                ->where('id', '!=', $duplicate->keep_id)
                ->pluck('id');

            DB::table('orders')->whereIn('shop_service_id', $oldIds)->update(['shop_service_id' => $duplicate->keep_id]);
            DB::table('shop_services')->whereIn('id', $oldIds)->delete();
        }

        Schema::table('shop_services', function (Blueprint $table) {
            $table->unique(['shop_id', 'service_id']);
            $table->dropIndex(['shop_id', 'service_id']);
            $table->dropSoftDeletes();
        });
    }
};
