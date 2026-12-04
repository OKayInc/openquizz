<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->unsignedInteger('admission_price_minor')->nullable();
            $table->char('admission_currency', 3)->nullable();
            $table->timestamp('published_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->dropColumn(['admission_price_minor', 'admission_currency', 'published_at']);
        });
    }
};
