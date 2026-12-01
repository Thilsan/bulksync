<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            // How many products the shoot covered, as the photographer counts
            // them — not the photo count, which the upload works out itself.
            // Nullable for the shoots uploaded before the field existed.
            $table->unsignedInteger('quantity')->nullable()->after('brand');
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
