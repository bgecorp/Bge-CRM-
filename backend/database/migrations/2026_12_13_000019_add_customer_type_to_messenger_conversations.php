<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who the customer says they are, picked from the three buttons the bot sends first:
 * sari_sari (sari-sari store owner), grocery (grocery owner) or agent (agent of a distributor).
 * A bot message that carried those three buttons is marked has_choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->string('customer_type', 20)->nullable()->after('customer_name');
        });
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->boolean('has_choice')->default(false)->after('has_form');
        });
    }

    public function down(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->dropColumn('customer_type');
        });
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->dropColumn('has_choice');
        });
    }
};
