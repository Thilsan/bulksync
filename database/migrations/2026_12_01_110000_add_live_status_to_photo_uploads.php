<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a shoot's products are actually live on the store, as the team
 * checks it after the edit: Ongoing, Live, Partially live, Not mapped, Wrong
 * push. Set by hand — "pushed" is something the app knows, "right product,
 * showing on the site" is something a person has to look at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->string('live_status', 30)->nullable()->after('verified_at');
            $table->foreignId('live_status_by')->nullable()->after('live_status')->constrained('users')->nullOnDelete();
            $table->timestamp('live_status_at')->nullable()->after('live_status_by');
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('live_status_by');
            $table->dropColumn(['live_status', 'live_status_at']);
        });
    }
};
