<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Messenger bot's instructions. Every save adds a row, so earlier versions can be
 * restored; the newest row is the one in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_instruction_versions', function (Blueprint $table) {
            $table->id();
            // {tone, offer, faqs, collect, store_types, kits, handover, never_say, detailed}
            $table->json('content');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            // Set when this version was made by restoring an earlier one.
            $table->unsignedBigInteger('restored_from')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_instruction_versions');
    }
};
