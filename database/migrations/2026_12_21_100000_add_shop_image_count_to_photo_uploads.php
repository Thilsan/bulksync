<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many images the shoot's products have on Shopify, read from Shopify
 * itself. The Photo Editor's own count only knows what it pushed; photos
 * edited elsewhere and uploaded by hand in the admin show up only here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->unsignedInteger('shop_image_count')->nullable()->after('shop_total_skus');
            $table->timestamp('shop_images_checked_at')->nullable()->after('shop_image_count');
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn(['shop_image_count', 'shop_images_checked_at']);
        });
    }
};
