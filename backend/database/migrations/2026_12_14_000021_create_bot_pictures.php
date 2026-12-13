<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pictures the bot can send in Messenger (Settings > Pictures the bot can send): the owner adds
 * each one with a name and a line that says when to send it. A bot message that is one of these
 * pictures keeps the picture's name in image_label.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_pictures', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('send_when', 300);
            $table->string('image_path');
            $table->string('image_media_type', 20);
            // The long random part of the picture's address. Messenger fetches the picture from this
            // site, so the address works without signing in; the code is what keeps it from being guessed.
            $table->string('code', 40)->unique();
            $table->timestamps();
        });
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->string('image_label', 80)->nullable()->after('image_media_type');
        });
    }

    public function down(): void
    {
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->dropColumn('image_label');
        });
        Schema::dropIfExists('bot_pictures');
    }
};
