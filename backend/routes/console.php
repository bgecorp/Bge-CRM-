<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// One-time setup: create the first super admin (asks for name, email and password).
Artisan::command('crm:create-admin', function () {
    $name = $this->ask('Name');
    $email = $this->ask('Email');
    $password = $this->secret('Password (at least 8 characters, hidden while typing)');

    $validator = Illuminate\Support\Facades\Validator::make(
        compact('name', 'email', 'password'),
        ['name' => 'required', 'email' => 'required|email|unique:users,email', 'password' => 'required|min:8'],
    );
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    App\Models\User::create(compact('name', 'email', 'password') + ['role' => App\Models\User::SUPER_ADMIN]);
    $this->info("Super admin {$email} created. Sign in at the CRM page.");
})->purpose('Create a super admin account');

// Messenger bot: answers chats whose waiting time is over, and runs photo checks.
// The server starts this every minute; it keeps looking every few seconds for most of
// that minute, so a waiting customer is answered within seconds of their time coming up.
Artisan::command('messenger:tick {--once : Look once and stop}', function (App\Services\MessengerBot\Conversations $conversations, App\Services\Sms\SmsOutreach $texts) {
    $until = now()->addSeconds(50);
    $texted = null;
    do {
        $answered = $conversations->answerDue();
        $followed = $conversations->followUpDue();
        $checked = $conversations->runPendingChecks();
        if ($answered || $followed || $checked) {
            $this->info("Answered {$answered} chat(s), sent {$followed} follow-up(s), checked {$checked} application(s).");
        }
        // Text messages the system sends on its own: once a minute is plenty, and it keeps them leaving the SIM slowly.
        if ($texted === null) {
            try {
                $texted = $texts->run();
            } catch (Throwable $e) {
                // Whatever goes wrong with the texts, Messenger chats are still answered.
                $texted = 0;
                report($e);
            }
            if ($texted) {
                $this->info("Sent {$texted} text message(s).");
            }
        }
        if ($this->option('once') || now()->gte($until)) {
            break;
        }
        sleep(5);
    } while (true);
})->purpose('Answer waiting Messenger chats and check new applications');

Schedule::command('messenger:tick')->everyMinute()->withoutOverlapping(3);

// Free-trial check-ins: every approved application gets its reminder on the Follow-ups page.
// Approving makes it at once; this catches the ones approved before the reminder existed.
Artisan::command('crm:trial-check-ins', function (App\Services\TrialCheckIns $checkIns) {
    $this->info("Looked at {$checkIns->syncRecent()} approved application(s).");
})->purpose('Make the free-trial check-in reminders for approved applications');

Schedule::command('crm:trial-check-ins')->hourly()->withoutOverlapping(10);
