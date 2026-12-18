<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text messages (SMS) the system sends on its own: "we received your application", "you are
 * approved", and the follow-ups to a store that has not ordered yet. One row per text, so each
 * goes out once. The texts themselves are kept in the chat of that number (Conversations page).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_notices', function (Blueprint $table) {
            $table->id();
            // +639XXXXXXXXX
            $table->string('phone', 20)->index();
            $table->foreignId('store_application_id')->nullable()->constrained('store_applications')->nullOnDelete();
            // received | approved | follow_up_1, follow_up_2, …
            $table->string('kind', 30);
            // sending (claimed, on its way) | sent | failed | skipped
            $table->string('status', 10);
            $table->timestamp('created_at')->nullable();

            // Each text goes to an application once, even when two runs look at the same moment.
            $table->unique(['store_application_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_notices');
    }
};
