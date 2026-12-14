<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who published the shoot's products on Shopify, read from the products'
 * Shopify history when the live status is set automatically. "" means the
 * history was read and named nobody, so it is not asked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->string('shop_published_by', 150)->nullable()->after('shop_total_skus');
            $table->timestamp('shop_published_at')->nullable()->after('shop_published_by');
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn(['shop_published_by', 'shop_published_at']);
        });
    }
};
