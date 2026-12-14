<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the customer was told in Messenger that the AI check approved them
 * (Settings > Automatic approval): waiting, sent, failed or skipped. Empty = no message was planned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_applications', function (Blueprint $table) {
            $table->string('approved_message', 10)->nullable()->after('auto_approved');
        });
    }

    public function down(): void
    {
        Schema::table('store_applications', function (Blueprint $table) {
            $table->dropColumn('approved_message');
        });
    }
};
