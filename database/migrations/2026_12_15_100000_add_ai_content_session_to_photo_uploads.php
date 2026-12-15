<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The AI Content run started from a shoot for its SKUs, so the shoot can link to it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->foreignId('ai_content_session_id')->nullable()->after('shop_published_at')
                ->constrained('ai_content_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_content_session_id');
        });
    }
};
