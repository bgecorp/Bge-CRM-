<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text messages: staff can give one chat more bot texts for the day (the button in the chat).
 * The extra counts only on the day it was given; after midnight the normal limit is back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->unsignedInteger('sms_extra_replies')->default(0);
            $table->timestamp('sms_extended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->dropColumn(['sms_extra_replies', 'sms_extended_at']);
        });
    }
};
