<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            // This customer's chat in ManyChat's inbox, where staff can read and reply. ManyChat does not
            // share Meta's own customer number, so a Business Suite link cannot be built from it.
            $table->string('chat_url', 500)->nullable()->after('customer_name');
        });
    }

    public function down(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            $table->dropColumn('chat_url');
        });
    }
};
