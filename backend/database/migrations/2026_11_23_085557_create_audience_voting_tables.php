<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_votings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('mode', 20)->default('in_person');
            $table->string('style', 20)->default('pick');
            $table->unsignedSmallInteger('max_picks')->default(1);
            $table->string('status', 20)->default('not_started');
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->timestamp('settings_locked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('voter_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('batch', 60);
            $table->string('label', 30);
            $table->string('code_hash', 64);
            $table->string('status', 20)->default('unused');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'code_hash']);
            $table->unique(['event_id', 'label']);
        });

        Schema::create('ballots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('voter_type', 10);
            $table->foreignId('voter_code_id')->nullable()->constrained('voter_codes')->restrictOnDelete();
            $table->string('voter_key', 64);
            $table->string('device_hash', 64);
            $table->string('status', 10)->default('valid');
            $table->string('invalid_reason')->nullable();
            $table->timestamps();

            // One ballot per voter, enforced by the database even when two requests arrive together.
            $table->unique(['event_id', 'voter_key']);
            $table->index(['event_id', 'device_hash']);
            $table->index(['event_id', 'status']);
        });

        Schema::create('ballot_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ballot_id')->constrained()->restrictOnDelete();
            $table->foreignId('participant_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('value');

            $table->unique(['ballot_id', 'participant_id']);
        });

        Schema::create('vote_email_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('email_hash', 64);
            $table->string('code_hash', 64);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['event_id', 'email_hash']);
        });

        DB::statement("ALTER TABLE event_votings ADD CONSTRAINT event_votings_mode_check CHECK (mode IN ('in_person','online'))");
        DB::statement("ALTER TABLE event_votings ADD CONSTRAINT event_votings_style_check CHECK (style IN ('pick','ranked','stars'))");
        DB::statement("ALTER TABLE event_votings ADD CONSTRAINT event_votings_status_check CHECK (status IN ('not_started','open','closed'))");
        DB::statement("ALTER TABLE voter_codes ADD CONSTRAINT voter_codes_status_check CHECK (status IN ('unused','used','revoked'))");
        DB::statement("ALTER TABLE ballots ADD CONSTRAINT ballots_status_check CHECK (status IN ('valid','invalid'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('vote_email_challenges');
        Schema::dropIfExists('ballot_items');
        Schema::dropIfExists('ballots');
        Schema::dropIfExists('voter_codes');
        Schema::dropIfExists('event_votings');
    }
};