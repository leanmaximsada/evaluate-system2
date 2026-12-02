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
            $table->string('ranking_method', 20)->default('judges');
        });

        // Events that already mixed in the audience keep doing so.
        DB::statement("UPDATE event_votings SET ranking_method = 'combined' WHERE mix_audience_percent > 0");

        DB::statement('ALTER TABLE event_votings DROP CONSTRAINT IF EXISTS event_votings_mix_check');
        DB::statement('ALTER TABLE event_votings ADD CONSTRAINT event_votings_mix_check CHECK (mix_audience_percent BETWEEN 0 AND 99)');
        DB::statement("ALTER TABLE event_votings ADD CONSTRAINT event_votings_method_check CHECK (ranking_method IN ('judges','audience','combined'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE event_votings DROP CONSTRAINT IF EXISTS event_votings_method_check');
        DB::statement('ALTER TABLE event_votings DROP CONSTRAINT IF EXISTS event_votings_mix_check');
        DB::statement('ALTER TABLE event_votings ADD CONSTRAINT event_votings_mix_check CHECK (mix_audience_percent BETWEEN 0 AND 90)');

        Schema::table('event_votings', function (Blueprint $table) {
            $table->dropColumn('ranking_method');
        });
    }
};