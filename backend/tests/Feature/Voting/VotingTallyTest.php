<?php

namespace Tests\Feature\Voting;

use App\Models\Ballot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesVotingFixtures;
use Tests\TestCase;

class VotingTallyTest extends TestCase
{
    use RefreshDatabase, CreatesVotingFixtures;

    private function vote($event, string $code, array $items): void
    {
        $this->postJson($this->voteUrl($event), ['code' => $code, 'items' => $items])->assertCreated();
    }

    private function tally($event, User $admin)
    {
        return $this->spa()->actingAs($admin, 'sanctum')->getJson($this->votingUrl($event, '/tally'))->assertOk();
    }

    public function test_pick_votes_are_counted_and_ranked(): void
    {
        [$event, $p, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 4);

        foreach ([[0, 0], [1, 0], [2, 1], [3, 2]] as [$i, $choice]) {
            $this->vote($event, $codes[$i]['code'], [['participant_id' => $p[$choice]->id]]);
        }

        $this->tally($event, $admin)
            ->assertJsonPath('data.summary.valid_ballots', 4)
            ->assertJsonPath('data.rows.0.number', '1')->assertJsonPath('data.rows.0.score', '2.00')->assertJsonPath('data.rows.0.rank', 1)
            ->assertJsonPath('data.rows.1.number', '2')->assertJsonPath('data.rows.1.score', '1.00')->assertJsonPath('data.rows.1.rank', 2)
            ->assertJsonPath('data.rows.2.number', '3')->assertJsonPath('data.rows.2.rank', 2)->assertJsonPath('data.rows.2.tied', true);
    }

    public function test_ranked_points_and_ties_follow_the_standard_policy(): void
    {
        [$event, $p, $admin] = $this->votingEvent(style: 'ranked');
        $codes = $this->makeCodes($event, $admin, 2);

        // Voter A: 1 first (3), 2 second (2), 3 third (1). Voter B: 2 first (3), 1 second (2).
        $this->vote($event, $codes[0]['code'], [['participant_id' => $p[0]->id], ['participant_id' => $p[1]->id], ['participant_id' => $p[2]->id]]);
        $this->vote($event, $codes[1]['code'], [['participant_id' => $p[1]->id], ['participant_id' => $p[0]->id]]);

        $this->tally($event, $admin)
            ->assertJsonPath('data.rows.0.score', '5.00')->assertJsonPath('data.rows.0.rank', 1)->assertJsonPath('data.rows.0.tied', true)
            ->assertJsonPath('data.rows.1.score', '5.00')->assertJsonPath('data.rows.1.rank', 1)
            ->assertJsonPath('data.rows.2.score', '1.00')->assertJsonPath('data.rows.2.rank', 3);
    }

    public function test_stars_are_averaged(): void
    {
        [$event, $p, $admin] = $this->votingEvent(style: 'stars');
        $codes = $this->makeCodes($event, $admin, 2);

        $this->vote($event, $codes[0]['code'], [['participant_id' => $p[0]->id, 'value' => 5], ['participant_id' => $p[1]->id, 'value' => 3]]);
        $this->vote($event, $codes[1]['code'], [['participant_id' => $p[0]->id, 'value' => 4]]);

        $this->tally($event, $admin)
            ->assertJsonPath('data.rows.0.number', '1')->assertJsonPath('data.rows.0.score', '4.50')->assertJsonPath('data.rows.0.votes', 2)
            ->assertJsonPath('data.rows.1.number', '2')->assertJsonPath('data.rows.1.score', '3.00')->assertJsonPath('data.rows.1.rank', 2)
            ->assertJsonPath('data.rows.2.score', null)->assertJsonPath('data.rows.2.rank', null);
    }

    public function test_without_ballots_nobody_is_ranked(): void
    {
        [$event, , $admin] = $this->votingEvent();

        $this->tally($event, $admin)->assertJsonPath('data.summary.valid_ballots', 0)->assertJsonPath('data.rows.0.score', null)->assertJsonPath('data.rows.0.rank', null);
    }

    public function test_invalid_ballots_are_not_counted_until_restored(): void
    {
        [$event, $p, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);

        $this->vote($event, $codes[0]['code'], [['participant_id' => $p[0]->id]]);
        $this->vote($event, $codes[1]['code'], [['participant_id' => $p[0]->id]]);
        $ids = Ballot::pluck('id')->all();

        $actor = fn () => $this->spa()->actingAs($admin, 'sanctum');
        $actor()->postJson($this->votingUrl($event, '/ballots/invalidate'), ['ballot_ids' => [$ids[0]], 'reason' => 'Duplicate'])->assertOk();

        $this->tally($event, $admin)->assertJsonPath('data.rows.0.score', '1.00')->assertJsonPath('data.summary.invalid_ballots', 1);

        $actor()->postJson($this->votingUrl($event, '/ballots/restore'), ['ballot_ids' => [$ids[0]]])->assertOk();
        $this->tally($event, $admin)->assertJsonPath('data.rows.0.score', '2.00');
    }

    public function test_the_tally_is_for_administrators_only(): void
    {
        [$event, , $admin] = $this->votingEvent();
        $judge = User::factory()->judge()->create();

        $this->getJson($this->votingUrl($event, '/tally'))->assertUnauthorized();
        $this->spa()->actingAs($judge, 'sanctum')->getJson($this->votingUrl($event, '/tally'))->assertForbidden();
    }
}