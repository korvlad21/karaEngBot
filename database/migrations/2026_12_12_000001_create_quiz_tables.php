<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('words', function (Blueprint $table) {
            $table->id();
            $table->string('eng', 160);
            $table->string('rus', 160);
            $table->string('tran')->default('');
            $table->unique(['eng', 'rus']);
        });

        Schema::create('players', function (Blueprint $table) {
            $table->bigInteger('chat_id')->primary();
            $table->string('username');
            $table->unsignedBigInteger('total_count')->default(0);
            $table->unsignedBigInteger('total_true')->default(0);
            $table->unsignedSmallInteger('cycle_true')->default(0);
            $table->json('mistakes')->nullable();
            $table->json('question')->nullable();
            $table->text('last_message')->nullable();
            $table->bigInteger('last_update')->nullable();
        });

        Schema::create('word_stats', function (Blueprint $table) {
            $table->bigInteger('chat_id');
            $table->foreign('chat_id')->references('chat_id')->on('players')->cascadeOnDelete();
            $table->foreignId('word_id')->constrained()->cascadeOnDelete();
            $table->primary(['chat_id', 'word_id']);
            $table->unsignedBigInteger('win')->default(0);
            $table->unsignedBigInteger('los')->default(0);
            $table->text('last_wrong_answer')->nullable();
            $table->string('correct_answer')->nullable();
            $table->string('question_type', 3)->nullable();
            $table->dateTime('last_error_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('word_stats');
        Schema::dropIfExists('players');
        Schema::dropIfExists('words');
    }
};
