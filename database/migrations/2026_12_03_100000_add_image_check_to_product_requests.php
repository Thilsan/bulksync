<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_request_skus', function (Blueprint $table) {
            // null = never checked; false = on Shopify with no picture; true = has one.
            $table->boolean('has_images')->nullable()->after('has_description');
            $table->timestamp('images_checked_at')->nullable()->after('has_images');
            // The SKU was put forward for a photoshoot because it has no picture.
            $table->timestamp('photoshoot_requested_at')->nullable()->after('images_checked_at');
        });

        Schema::table('product_requests', function (Blueprint $table) {
            $table->string('images_check_status', 20)->nullable();   // running | done | failed
            $table->timestamp('images_checked_at')->nullable();
            $table->string('images_check_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_request_skus', function (Blueprint $table) {
            $table->dropColumn(['has_images', 'images_checked_at', 'photoshoot_requested_at']);
        });

        Schema::table('product_requests', function (Blueprint $table) {
            $table->dropColumn(['images_check_status', 'images_checked_at', 'images_check_error']);
        });
    }
};
