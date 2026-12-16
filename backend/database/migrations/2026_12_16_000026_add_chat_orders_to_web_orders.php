<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Orders the Messenger bot takes in a chat land on the Web Orders page too, with a link to the chat and the customer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_orders', function (Blueprint $table) {
            // website | messenger | test_chat
            $table->string('source', 20)->default('website');
            $table->foreignId('messenger_conversation_id')->nullable()->constrained('messenger_conversations')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('web_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('messenger_conversation_id');
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('source');
        });
    }
};
