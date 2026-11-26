<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_votings', function (Blueprint $table) {
            $table->boolean('show_live_totals')->default(false);
            $table->unsignedSmallInteger('mix_audience_percent')->default(0);
            $table->unsignedSmallInteger('people_choice_top')->default(3);
        });

        DB::statement('ALTER TABLE event_votings ADD CONSTRAINT event_votings_mix_check CHECK (mix_audience_percent BETWEEN 0 AND 90)');
        DB::statement('ALTER TABLE event_votings ADD CONSTRAINT event_votings_top_check CHECK (people_choice_top BETWEEN 1 AND 10)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE event_votings DROP CONSTRAINT IF EXISTS event_votings_mix_check');
        DB::statement('ALTER TABLE event_votings DROP CONSTRAINT IF EXISTS event_votings_top_check');

        Schema::table('event_votings', function (Blueprint $table) {
            $table->dropColumn(['show_live_totals', 'mix_audience_percent', 'people_choice_top']);
        });
    }
};