<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free-trial applications from store owners (typed in by staff now, from Messenger later).
 * Each keeps its photos, Claude's check, and the decision a person made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_applications', function (Blueprint $table) {
            $table->id();
            // manual | messenger
            $table->string('source', 20)->default('manual');
            // new | approved | rejected
            $table->string('status', 20)->default('new');
            $table->string('store_name');
            $table->string('owner_name')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('messenger_url', 500)->nullable();
            // The chat platform's id for this person, to match later messages to this application.
            $table->string('external_id', 100)->nullable()->index();
            $table->string('notes', 2000)->nullable();
            // Claude's photo and permit check (see PhotoCheck::parse), and when it ran.
            $table->json('check')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('check_error', 500)->nullable();
            // The store type a person chose when approving.
            $table->string('category', 30)->nullable();
            $table->string('review_notes', 1000)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            // The customer record created on approval.
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('store_application_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_application_id')->constrained('store_applications')->cascadeOnDelete();
            // store_photo | permit
            $table->string('kind', 20);
            // Path on the private disk; never served without signing in.
            $table->string('path');
            $table->string('media_type', 40);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_application_files');
        Schema::dropIfExists('store_applications');
    }
};
