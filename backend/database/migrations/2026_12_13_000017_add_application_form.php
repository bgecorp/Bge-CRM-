<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_conversations', function (Blueprint $table) {
            // The customer's own link to the application form: bgecorpsales.com/apply/<token>.
            $table->string('form_token', 64)->nullable()->unique()->after('chat_url');
            $table->timestamp('form_sent_at')->nullable()->after('form_token');
            $table->timestamp('form_submitted_at')->nullable()->after('form_sent_at');
        });
        Schema::table('messenger_messages', function (Blueprint $table) {
            // True on the bot reply that carried the "fill in the form" button.
            $table->boolean('has_form')->default(false)->after('image_media_type');
        });
        Schema::table('store_applications', function (Blueprint $table) {
            // The store type the customer picked in the form. The team still decides `category`.
            $table->string('stated_category', 30)->nullable()->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('messenger_conversations', fn (Blueprint $table) => $table->dropColumn(['form_token', 'form_sent_at', 'form_submitted_at']));
        Schema::table('messenger_messages', fn (Blueprint $table) => $table->dropColumn('has_form'));
        Schema::table('store_applications', fn (Blueprint $table) => $table->dropColumn('stated_category'));
    }
};
