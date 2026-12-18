<?php

/*
 * Text messages (SMS). An Android phone with a SIM does the sending and the receiving: the app
 * "SMS Gateway for Android" on it takes what this site wants sent, and posts every text that
 * arrives to this site. The owner connects the phone in Settings > Text messages (SMS).
 */
return [
    'gateway' => [
        // The app's own cloud server, which passes what this site sends on to the phone.
        'base_url' => rtrim(env('SMS_GATEWAY_URL', 'https://api.sms-gate.app/3rdparty/v1'), '/'),
        // A text the phone has not sent after this many seconds is dropped, so an old one never
        // goes out late: an answer to a customer, and a text the system sends on its own.
        'reply_ttl' => 6 * 3600,
        'automatic_ttl' => 12 * 3600,
    ],

    // Where the phone posts each text that arrives. The long random code after it is the check.
    'incoming_url' => rtrim(env('SMS_INCOMING_URL', 'https://bgecorpsales.com/api/sms/incoming'), '/'),

    // More texts than this from one number in a minute are ignored.
    'max_messages_per_minute' => 10,
    // After this many bot texts to one number in a day the bot stops there and asks for a person.
    // The count starts again at midnight (the timezone below), and the bot then answers again by itself.
    'max_bot_replies_per_day' => 25,
    // What the button in a chat adds for that day ("Give 25 more texts today").
    'extra_bot_replies' => 25,
    // Sent once that day, when the customer texts again after the limit. Kept under 160 characters (one text).
    // Reworded? Keep the start the same as Conversations::SMS_LIMIT_START, which finds it in a chat.
    'limit_reply' => 'Pasensya na po, naabot na ang limit ng text replies namin today. Text po ulit bukas, o i-message kami sa Facebook: Free Sample LongLife Corn Coffee. Salamat po!',
    // The longest text that goes out (four parts of a plain text).
    'max_chars' => 600,

    // Texts the system sends on its own (received, approved, follow-ups): how many in one look
    // (it looks once a minute), so they leave the SIM slowly, like a person texting.
    'automatic_per_run' => 3,
    // One that is this many hours late is skipped instead of sent late.
    'late_hours' => 24,
    // A number that got the "we received your application" text is not sent it again for this many days.
    'received_again_days' => 7,
    // After a text could not be handed to the phone, the automatic texts wait this many minutes before trying again.
    'pause_minutes_after_failure' => 5,
    // A text that could not be handed over this many times is given up.
    'tries' => 3,

    // Added to the first text the system sends a number on its own, so the customer knows how to stop them.
    'stop_hint' => "Reply STOP kung ayaw n'yo ng text.",
    // The one line a customer gets back after texting STOP.
    'stop_reply' => 'OK po, hindi na kami magte-text sa inyo. Salamat po!',
    // What the Settings screen's test button sends.
    'test_text' => 'Test po ito mula sa LongLife. Gumagana ang text!',

    'timezone' => 'Asia/Manila',
];
