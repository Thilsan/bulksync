<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How far each person has read each request's Discussion — what turns
        // "someone wrote something" into a badge only the others see.
        Schema::create('product_request_chat_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_activity_id')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'product_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_request_chat_reads');
    }
};
