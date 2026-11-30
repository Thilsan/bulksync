<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per folder the photographer sends: the shoot it came from and
        // where in the bucket it went.
        Schema::create('photo_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('shoot_date');
            $table->string('category');
            $table->string('brand');
            $table->string('folder_name');
            $table->string('prefix', 500)->unique();
            $table->string('status', 20)->default('uploading');
            $table->unsignedInteger('file_count')->default(0);
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->unsignedInteger('uploaded_count')->default(0);
            $table->unsignedBigInteger('uploaded_bytes')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index('shoot_date');
            $table->index('brand');
            $table->index(['status', 'created_at']);
        });

        // One row per image, so a half-finished upload can say exactly which
        // files are missing from the bucket.
        Schema::create('photo_upload_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('photo_upload_id')->constrained()->cascadeOnDelete();
            $table->string('relative_path', 1000);
            $table->string('object_key', 1000);
            $table->unsignedBigInteger('size');
            $table->string('content_type', 100);
            $table->string('status', 20)->default('pending');
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();

            $table->index(['photo_upload_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_upload_files');
        Schema::dropIfExists('photo_uploads');
    }
};
