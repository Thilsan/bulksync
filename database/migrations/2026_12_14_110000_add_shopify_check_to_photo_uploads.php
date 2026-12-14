<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last Shopify check of a shoot's own SKUs (the ones its photos were
 * edited for): when it ran and how many of them were published, so the live
 * status can say "4 of 6 live" and the hourly check can go oldest first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->timestamp('shop_checked_at')->nullable()->after('live_status_at');
            $table->unsignedInteger('shop_live_skus')->nullable()->after('shop_checked_at');
            $table->unsignedInteger('shop_total_skus')->nullable()->after('shop_live_skus');
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn(['shop_checked_at', 'shop_live_skus', 'shop_total_skus']);
        });
    }
};
