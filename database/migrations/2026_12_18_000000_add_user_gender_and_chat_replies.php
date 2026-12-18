<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('gender', 6)->nullable();
        });
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->foreignId('reply_to_id')->nullable()->constrained('chat_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reply_to_id');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('gender');
        });
    }
};
