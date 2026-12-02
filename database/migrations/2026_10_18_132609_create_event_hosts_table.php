<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_hosts', function (Blueprint $table) {
            $table->foreignId('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['trivia_event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_hosts');
    }
};
