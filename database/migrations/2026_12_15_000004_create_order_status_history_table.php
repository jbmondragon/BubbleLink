<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records when each order entered each status, so turnaround time can be measured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_status_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('order_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->unsignedInteger('changed_by_user_id')->nullable();
            $table->dateTime('changed_at');

            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('changed_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['to_status', 'changed_at']);
        });

        // Every order starts as pending. Later changes to existing orders were never timed, so they are not guessed.
        DB::table('order_status_history')->insertUsing(
            ['order_id', 'to_status', 'changed_by_user_id', 'changed_at'],
            DB::table('orders')
                ->whereNotNull('created_at')
                ->select('id', DB::raw("'pending'"), 'customer_id', 'created_at')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_history');
    }
};
