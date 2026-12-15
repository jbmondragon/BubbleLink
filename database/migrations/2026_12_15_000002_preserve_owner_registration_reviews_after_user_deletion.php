<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps audit log entries when the users they mention are deleted.
 *
 * The user links become null on delete, and names are copied onto each entry
 * so the log stays readable afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_registration_reviews', function (Blueprint $table) {
            $table->dropForeign(['shop_owner_user_id']);
            $table->dropForeign(['platform_admin_user_id']);
        });

        Schema::table('owner_registration_reviews', function (Blueprint $table) {
            $table->unsignedInteger('shop_owner_user_id')->nullable()->change();
            $table->unsignedInteger('platform_admin_user_id')->nullable()->change();
            $table->string('shop_owner_name')->nullable()->after('shop_owner_user_id');
            $table->string('platform_admin_name')->nullable()->after('platform_admin_user_id');

            $table->foreign('shop_owner_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('platform_admin_user_id')->references('id')->on('users')->nullOnDelete();
        });

        DB::table('owner_registration_reviews')->update([
            'shop_owner_name' => DB::raw('(select name from users where users.id = owner_registration_reviews.shop_owner_user_id)'),
            'platform_admin_name' => DB::raw('(select name from users where users.id = owner_registration_reviews.platform_admin_user_id)'),
        ]);
    }

    public function down(): void
    {
        // The original schema cannot hold entries for deleted users.
        DB::table('owner_registration_reviews')
            ->whereNull('shop_owner_user_id')
            ->orWhereNull('platform_admin_user_id')
            ->delete();

        Schema::table('owner_registration_reviews', function (Blueprint $table) {
            $table->dropForeign(['shop_owner_user_id']);
            $table->dropForeign(['platform_admin_user_id']);
        });

        Schema::table('owner_registration_reviews', function (Blueprint $table) {
            $table->dropColumn(['shop_owner_name', 'platform_admin_name']);
            $table->unsignedInteger('shop_owner_user_id')->nullable(false)->change();
            $table->unsignedInteger('platform_admin_user_id')->nullable(false)->change();

            $table->foreign('shop_owner_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('platform_admin_user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
