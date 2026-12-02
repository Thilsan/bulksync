<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A small preview of each photo, so the shoot page can show what is in a
 * folder without pulling 8 MB originals into the browser.
 *
 *   thumb_key        where the preview is in the bucket (not on this server).
 *   thumb_failed_at  set when the photo could not be read, so it is not
 *                    tried again on every visit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_upload_files', function (Blueprint $table) {
            $table->string('thumb_key', 1000)->nullable()->after('object_key');
            $table->timestamp('thumb_failed_at')->nullable()->after('uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::table('photo_upload_files', function (Blueprint $table) {
            $table->dropColumn(['thumb_key', 'thumb_failed_at']);
        });
    }
};
