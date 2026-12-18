<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('admin_live_requests', function (Blueprint $table) {
            $table->id();
            $table->string('type'); // 'chat' | 'call'
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade'); // customer who started
            $table->foreignId('astrologer_id')->constrained('users')->onDelete('cascade'); // astrologer being contacted
            $table->foreignId('chat_id')->nullable()->constrained('chats')->onDelete('cascade');
            $table->string('room_id')->nullable(); // chat id used as signaling room
            $table->string('status')->default('pending'); // pending, responded, rejected, ended
            $table->timestamp('started_at')->nullable();
            $table->timestamp('responded_at')->nullable(); // astrologer accepted/picked up
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_seconds')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['astrologer_id', 'status']);
            $table->index(['type', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_live_requests');
    }
};
