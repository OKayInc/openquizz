<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_images', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_question_id')->constrained()->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('mime', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->unique(['trivia_question_id', 'position']);
        });

        Schema::table('question_options', function (Blueprint $table): void {
            $table->string('image_path')->nullable();
            $table->string('image_mime', 32)->nullable();
            $table->unsignedInteger('image_size_bytes')->nullable();
            $table->char('image_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('question_options', function (Blueprint $table): void {
            $table->dropColumn(['image_path', 'image_mime', 'image_size_bytes', 'image_sha256']);
        });

        Schema::dropIfExists('question_images');
    }
};
