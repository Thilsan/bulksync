<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Ads' own figures per campaign and day, as the Ads account reports
 * them: conversions and conversion value under the account's attribution,
 * which GA4's API does not expose. A Google Ads Script posts them here.
 *
 * Amounts are kept in the account's currency, as Ads reports them, and
 * converted only for display. One row per account, campaign and day, so the
 * table is bounded by campaigns × days and pruned after three years.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_ads_daily', function (Blueprint $table) {
            $table->id();
            $table->string('customer_id', 20);   // digits only, no dashes
            $table->string('campaign_id', 30);
            $table->string('campaign_name');
            $table->date('date');
            $table->char('currency', 3);
            $table->decimal('cost', 14, 4)->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->decimal('conversions', 14, 4)->default(0);
            $table->decimal('conversions_value', 16, 4)->default(0);
            $table->timestamp('synced_at')->nullable();

            $table->unique(['customer_id', 'campaign_id', 'date']);
            $table->index(['customer_id', 'date']);
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->string('google_ads_customer_id', 20)->nullable()->after('ga4_property_id');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('google_ads_customer_id');
        });

        Schema::dropIfExists('google_ads_daily');
    }
};
