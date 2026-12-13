<?php

use App\Services\MessengerBot\BotInstructions;
use Illuminate\Database\Migrations\Migration;

/**
 * The owner's rule (2026-12-13): the bot answers all the time and only speaks of a person when the
 * customer asks for one. The fixed rules in code already say so. This brings the saved "hand over"
 * section in line with it, as a new version, but only if nobody has rewritten that section.
 */
return new class extends Migration
{
    public const OLD = <<<'TXT'
Hand the chat to a person when:
- the customer complains or is upset
- they ask for a bulk order, a distributor or reseller deal, or a special price
- they ask something these instructions do not answer
- they ask to talk to a person
Tell the customer: "Sandali lang po, ipapasa ko po kayo sa aming team." Then stop answering that question.
TXT;

    public function up(): void
    {
        app(BotInstructions::class)->replaceUnchangedSection('handover', self::OLD, config('messenger_bot.draft.handover'));
    }

    public function down(): void {}
};
