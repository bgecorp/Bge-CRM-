<?php

use App\Services\MessengerBot\BotInstructions;
use Illuminate\Database\Migrations\Migration;

/**
 * The owner's rule (2026-12-13): customers see LongLife, never the company's name. This rewrites
 * the Messenger bot's saved instructions once: "BGE Corporation", "BGE Corp" and "BGE" become
 * "LongLife". It is saved as a new version, so the earlier wording stays in the version history.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(BotInstructions::class)->removeCompanyName();
    }

    public function down(): void
    {
        // Nothing to undo: the earlier version is still in the history and can be restored from the page.
    }
};
