<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messenger_conversations', function (Blueprint $table) {
            $table->id();
            // 'test' = started from the Conversations page. Real channels are added with the Messenger connection.
            $table->string('channel', 20)->default('test');
            $table->string('external_id', 100)->nullable();
            $table->string('customer_name')->nullable();
            // What the bot has collected so far: store_name, owner_name, phone, address.
            $table->json('details')->nullable();
            $table->boolean('needs_human')->default(false);
            $table->string('human_reason', 500)->nullable();
            $table->boolean('bot_paused')->default(false);
            $table->timestamp('last_customer_at')->nullable();
            $table->timestamp('last_staff_at')->nullable();
            $table->timestamp('last_bot_at')->nullable();
            // When the bot should answer the waiting customer message(s). Null = nothing is waiting.
            $table->timestamp('answer_due_at')->nullable()->index();
            // Set while a reply is being written, so two processes never answer the same chat.
            $table->timestamp('answering_at')->nullable();
            $table->string('bot_error', 500)->nullable();
            $table->foreignId('store_application_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['channel', 'external_id']);
        });

        Schema::create('messenger_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('messenger_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('sender', 10); // customer | bot | staff
            $table->text('text')->nullable();
            $table->string('image_path')->nullable();
            $table->string('image_media_type', 20)->nullable();
            $table->string('external_id', 150)->nullable()->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messenger_messages');
        Schema::dropIfExists('messenger_conversations');
    }
};
