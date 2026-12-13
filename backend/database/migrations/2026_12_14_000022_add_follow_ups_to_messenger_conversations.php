<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up messages: while a customer has not filled in the form, the bot writes to them again
 * after they go quiet (Settings > Follow-up messages). Each chat keeps when its next follow-up
 * is due, how many went out since the customer last wrote, and whether the customer asked the
 * bot to stop. A bot message that was a follow-up is marked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->timestamp('follow_up_due_at')->nullable()->index();
            $table->unsignedTinyInteger('follow_ups_sent')->default(0);
            $table->boolean('follow_ups_stopped')->default(false);
        });
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->boolean('follow_up')->default(false)->after('has_choice');
        });
    }

    public function down(): void
    {
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->dropColumn('follow_up');
        });
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->dropIndex(['follow_up_due_at']);
            $table->dropColumn(['follow_up_due_at', 'follow_ups_sent', 'follow_ups_stopped']);
        });
    }
};
