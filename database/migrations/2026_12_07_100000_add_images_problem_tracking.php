<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_request_skus', function (Blueprint $table) {
            // The supplier's images for this SKU were wrong or missing; cleared once the right ones arrive.
            $table->timestamp('images_problem_at')->nullable();
        });

        Schema::table('product_requests', function (Blueprint $table) {
            $table->string('images_problem_note', 500)->nullable();
            // The stage the request was in when it was sent back to wait for images.
            $table->string('images_return_to', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_request_skus', fn (Blueprint $t) => $t->dropColumn('images_problem_at'));
        Schema::table('product_requests', fn (Blueprint $t) => $t->dropColumn(['images_problem_note', 'images_return_to']));
    }
};
