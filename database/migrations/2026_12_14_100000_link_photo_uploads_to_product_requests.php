<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            // The request the shoot was for. Optional: reshoots and catalogue
            // work have none. Deleting the request keeps the photos.
            $table->foreignId('product_request_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('photo_uploads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_request_id');
        });
    }
};
