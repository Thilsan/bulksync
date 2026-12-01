<?php

use App\Models\PhotoUpload;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A shoot can be edited one sub-folder at a time — mannequin shots in one
 * folder, flat-lays in another, each needing different settings.
 *
 *   photo_uploads.folders                  the first-level sub-folders that hold
 *                                          photos the editor can open ("" for
 *                                          photos sitting loose at the top), so
 *                                          a list of shoots can tell how far each
 *                                          folder has got without reading every
 *                                          file row.
 *   photo_edit_sessions.photo_upload_folder which of those folders a run edits;
 *                                          null when it edits the whole shoot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->json('folders')->nullable()->after('folder_name');
        });

        Schema::table('photo_edit_sessions', function (Blueprint $table) {
            $table->string('photo_upload_folder', 500)->nullable()->after('photo_upload_id');
        });

        // Shoots uploaded before this: work their folders out from the files.
        DB::table('photo_uploads')->select('id')->orderBy('id')->chunk(100, function ($uploads) {
            foreach ($uploads as $upload) {
                $paths = DB::table('photo_upload_files')->where('photo_upload_id', $upload->id)->pluck('relative_path');

                DB::table('photo_uploads')->where('id', $upload->id)
                    ->update(['folders' => json_encode(PhotoUpload::foldersFor($paths))]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('photo_edit_sessions', function (Blueprint $table) {
            $table->dropColumn('photo_upload_folder');
        });

        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn('folders');
        });
    }
};
