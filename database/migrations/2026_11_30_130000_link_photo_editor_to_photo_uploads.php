<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A third way into the photo editor: a shoot the photographer uploaded.
 *
 *   sessions.photo_upload_id  which upload this run edits, so the upload can
 *                             show how far its edit has got (editing, done,
 *                             on Shopify) without anyone keeping that in sync
 *   items.bucket_key          where the original sits in the photoshoot
 *                             bucket. Read straight from the disk, not via a
 *                             signed URL — a run can sit on the configure
 *                             screen for longer than any signed link lasts
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_edit_sessions', function (Blueprint $table) {
            $table->foreignId('photo_upload_id')->nullable()->after('source')
                ->constrained('photo_uploads')->nullOnDelete();
        });

        Schema::table('photo_edit_items', function (Blueprint $table) {
            $table->string('bucket_key', 1000)->nullable()->after('source_url');
        });
    }

    public function down(): void
    {
        Schema::table('photo_edit_items', function (Blueprint $table) {
            $table->dropColumn('bucket_key');
        });

        Schema::table('photo_edit_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('photo_upload_id');
        });
    }
};
