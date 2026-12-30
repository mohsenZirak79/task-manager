<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->json('mention_user_ids')->nullable();
            $table->boolean('is_forwarded')->default(false);
        });
        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->foreignId('pinned_message_id')->nullable()->constrained('chat_messages')->nullOnDelete();
            $table->unsignedBigInteger('message_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pinned_message_id');
            $table->dropColumn('message_revision');
        });
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropColumn(['mention_user_ids', 'is_forwarded']);
        });
    }
};
