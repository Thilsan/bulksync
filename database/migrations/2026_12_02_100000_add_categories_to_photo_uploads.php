<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A shoot can cover more than one category, and is no longer tagged with a brand.
 *
 *   categories  every category in the shoot. `category` stays, holding them
 *               joined ("Beauty, Home"), so anything that only shows a label
 *               keeps working; filters use `categories`.
 *   brand       now optional. Shoots sent before this keep theirs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->json('categories')->nullable()->after('category');
            $table->string('category')->nullable()->change();
            $table->string('brand')->nullable()->change();
        });

        DB::table('photo_uploads')->whereNotNull('category')->where('category', '!=', '')
            ->select('id', 'category')->orderBy('id')->chunk(200, function ($uploads) {
                foreach ($uploads as $upload) {
                    DB::table('photo_uploads')->where('id', $upload->id)
                        ->update(['categories' => json_encode([$upload->category])]);
                }
            });
    }

    public function down(): void
    {
        DB::table('photo_uploads')->whereNull('category')->update(['category' => '']);
        DB::table('photo_uploads')->whereNull('brand')->update(['brand' => '']);

        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn('categories');
            $table->string('category')->nullable(false)->change();
            $table->string('brand')->nullable(false)->change();
        });
    }
};
