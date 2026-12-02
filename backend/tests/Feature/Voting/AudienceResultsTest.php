<?php

namespace Tests\Feature\Voting;

use App\Enums\EventStatus;
use App\Models\Ballot;
use App\Models\BallotItem;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\User;
use App\Services\EvaluationService;
use App\Services\VotingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\CreatesForms;
use Tests\Concerns\CreatesScoringFixtures;
use Tests\Concerns\CreatesVotingFixtures;
use Tests\TestCase;

class AudienceResultsTest extends TestCase
{
    use RefreshDatabase, CreatesForms, CreatesScoringFixtures, CreatesVotingFixtures;

    private function actor(User $user): static
    {
        return $this->spa()->actingAs($user, 'sanctum');
    }

    /** @return array{0: Event, 1: Collection, 2: User} Three participants scored 90, 80 and 70, with audience voting open. */
    private function scored(array $voting = []): array
    {
        [$event, $version, $people, $judges, $admin] = $this->scoringEvent(3, 1, [100]);

        foreach ([90, 80, 70] as $i => $score) {
            app(EvaluationService::class)->submit($event, $people[$i], $judges[0], $this->scoreMap($version, [$score]), $judges[0]);
        }

        $v = new EventVoting();
        $v->event_id = $event->id;
        $v->enabled = true;
        $v->mode = 'in_person';
        $v->style = 'pick';
        $v->max_picks = 1;
        $v->status = 'open';
        $v->settings_locked_at = now();
        foreach ($voting as $field => $value) {
            $v->{$field} = $value;
        }
        $v->save();

        return [$event, $people, $admin];
    }

    /** @param list<int> $choices one ballot each: an index into $people */
    private function cast(Event $event, Collection $people, User $admin, array $choices): void
    {
        $codes = app(VotingService::class)->generateCodes($event, count($choices), 'T'.random_int(1, 99999), $admin);

        foreach ($choices as $i => $choice) {
            $this->postJson($this->voteUrl($event), ['code' => $codes[$i]['code'], 'items' => [['participant_id' => $people[$choice]->id]]])->assertCreated();
        }
    }

    private function finish(Event $event, bool $closeVoting = true): void
    {
        $event->forceFill(['status' => EventStatus::Completed])->save();

        if ($closeVoting) {
            EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        }
    }

    private function publish(Event $event, User $admin, array $extra = [])
    {
        return $this->actor($admin)->postJson("/api/v1/events/{$event->id}/results/publish", array_merge(['visibility' => 'rank_and_score', 'confirm' => true], $extra));
    }

    private function publicUrl(Event $event): string
    {
        return "/api/v1/public/events/{$event->code}/results";
    }

    /** @return list<string> */
    private function sortedKeys(array $data): array
    {
        $keys = array_keys($data);
        sort($keys);

        return $keys;
    }

    public function test_the_new_options_are_saved_validated_and_frozen(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);
        $url = $this->votingUrl($event);
        $base = ['enabled' => true, 'mode' => 'in_person', 'style' => 'pick', 'max_picks' => 1, 'opens_at' => null, 'closes_at' => null];

        $this->actor($admin)->putJson($url, $base + ['show_live_totals' => true, 'mix_audience_percent' => 30, 'people_choice_top' => 5])
            ->assertOk()
            ->assertJsonPath('data.show_live_totals', true)
            ->assertJsonPath('data.mix_audience_percent', 30)
            ->assertJsonPath('data.people_choice_top', 5);

        foreach ([['mix_audience_percent', 100], ['mix_audience_percent', -1], ['people_choice_top', 0], ['people_choice_top', 11], ['show_live_totals', 'maybe']] as [$field, $value]) {
            $this->actor($admin)->putJson($url, $base + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        [$open, , $other] = $this->votingEvent();
        $this->actor($other)->putJson($this->votingUrl($open), $base + ['mix_audience_percent' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('voting');
    }

    public function test_the_mix_combines_judges_and_audience_in_the_preview(): void
    {
        [$event, $people, $admin] = $this->scored(['mix_audience_percent' => 50]);
        $this->cast($event, $people, $admin, [2, 2, 2]);

        // Judges: 90, 80, 70. Audience share: 0, 0, 100. Half and half: 45, 40, 85.
        $this->actor($admin)->getJson("/api/v1/events/{$event->id}/results/preview")
            ->assertOk()
            ->assertJsonPath('data.ranking_mix.judges', 50)
            ->assertJsonPath('data.ranking_mix.audience', 50)
            ->assertJsonPath('data.rows.0.number', '3')->assertJsonPath('data.rows.0.rank', 1)->assertJsonPath('data.rows.0.score', '85.00')
            ->assertJsonPath('data.rows.1.number', '1')->assertJsonPath('data.rows.1.score', '45.00')
            ->assertJsonPath('data.rows.2.number', '2')->assertJsonPath('data.rows.2.score', '40.00');
    }

    public function test_a_mixed_ranking_needs_closed_voting_and_real_votes_then_is_frozen(): void
    {
        [$event, $people, $admin] = $this->scored(['mix_audience_percent' => 50]);
        $this->finish($event, closeVoting: false);

        // Voting is still open.
        $this->publish($event, $admin)->assertUnprocessable()->assertJsonValidationErrors('voting');

        // Closed, but nobody voted.
        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        $this->publish($event, $admin)->assertUnprocessable()->assertJsonValidationErrors('results');

        EventVoting::where('event_id', $event->id)->update(['status' => 'open']);
        $this->cast($event, $people, $admin, [2, 2, 2]);
        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);

        $this->publish($event, $admin)->assertCreated()->assertJsonPath('data.mix.audience', 50);

        $this->getJson($this->publicUrl($event))->assertOk()
            ->assertJsonPath('data.rows.0.number', '3')->assertJsonPath('data.rows.0.score', '85.00')
            ->assertJsonPath('data.ranking_mix.judges', 50)->assertJsonPath('data.ranking_mix.audience', 50)
            ->assertJsonPath('data.audience', null);
    }

    public function test_peoples_choice_is_published_as_its_own_ranking(): void
    {
        [$event, $people, $admin] = $this->scored(['people_choice_top' => 2]);
        $this->cast($event, $people, $admin, [2, 2, 1]);
        $this->finish($event);

        $this->publish($event, $admin, ['people_choice' => true])->assertCreated()->assertJsonPath('data.people_choice', true);

        $response = $this->getJson($this->publicUrl($event))->assertOk()
            ->assertJsonPath('data.ranking_mix', null)
            ->assertJsonPath('data.rows.0.number', '1')->assertJsonPath('data.rows.0.score', '90.00')
            ->assertJsonPath('data.audience.style', 'pick')
            ->assertJsonCount(2, 'data.audience.rows')
            ->assertJsonPath('data.audience.rows.0.number', '3')->assertJsonPath('data.audience.rows.0.rank', 1)->assertJsonPath('data.audience.rows.0.score', '2')
            ->assertJsonPath('data.audience.rows.1.number', '2')->assertJsonPath('data.audience.rows.1.score', '1');

        $this->assertSame(['name', 'number', 'rank', 'score', 'team_name', 'tied'], $this->sortedKeys($response->json('data.audience.rows.0')));
        $this->assertStringNotContainsString('participant_id', $response->getContent());
    }

    public function test_peoples_choice_follows_the_rank_only_visibility(): void
    {
        [$event, $people, $admin] = $this->scored();
        $this->cast($event, $people, $admin, [1, 1]);
        $this->finish($event);

        $this->publish($event, $admin, ['people_choice' => true, 'visibility' => 'rank_only'])->assertCreated();

        $row = $this->getJson($this->publicUrl($event))->assertOk()->json('data.audience.rows.0');
        $this->assertSame(['name', 'number', 'rank', 'team_name', 'tied'], $this->sortedKeys($row));
    }

    public function test_peoples_choice_cannot_be_published_without_voting_or_while_voting_is_open(): void
    {
        [$plain, , , , $admin] = $this->scoringEvent(2, 1, [100]);
        $plain->forceFill(['status' => EventStatus::Completed])->save();
        $this->publish($plain, $admin, ['people_choice' => true])->assertUnprocessable()->assertJsonValidationErrors('people_choice');

        [$event, $people, $admin2] = $this->scored();
        $this->cast($event, $people, $admin2, [0]);
        $this->finish($event, closeVoting: false);
        $this->publish($event, $admin2, ['people_choice' => true])->assertUnprocessable()->assertJsonValidationErrors('voting');

        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        $this->publish($event, $admin2, ['people_choice' => true])->assertCreated();
    }

    public function test_peoples_choice_is_the_first_reveal_step(): void
    {
        [$event, $people, $admin] = $this->scored();
        $this->cast($event, $people, $admin, [2, 2, 1]);
        $this->finish($event);
        $this->publish($event, $admin, ['people_choice' => true, 'reveal' => true])->assertCreated();

        $reveal = fn (string $action) => $this->actor($admin)->postJson("/api/v1/events/{$event->id}/reveal", ['action' => $action]);

        // Three places plus People's Choice. Nothing is public yet.
        $this->getJson($this->publicUrl($event))->assertOk()
            ->assertJsonPath('data.reveal.total_steps', 4)
            ->assertJsonPath('data.audience', null)
            ->assertJsonCount(0, 'data.rows');

        $this->actor($admin)->getJson("/api/v1/events/{$event->id}/reveal")
            ->assertJsonPath('data.steps.0.kind', 'people_choice')
            ->assertJsonPath('data.steps.1.kind', 'rank')->assertJsonPath('data.steps.1.rank', 3);

        $reveal('next')->assertOk();
        $this->getJson($this->publicUrl($event))->assertJsonPath('data.audience.rows.0.number', '3')->assertJsonCount(0, 'data.rows');

        $reveal('next')->assertOk();
        $this->getJson($this->publicUrl($event))->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.number', '3');

        $reveal('reset')->assertOk();
        $this->getJson($this->publicUrl($event))->assertJsonPath('data.audience', null);
    }

    public function test_running_totals_are_shown_to_voters_only_when_chosen_and_only_while_open(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);
        $url = $this->voteUrl($event);

        foreach ([0, 0] as $i => $choice) {
            $this->postJson($url, ['code' => $codes[$i]['code'], 'items' => [['participant_id' => $people[$choice]->id]]])->assertCreated();
        }

        $this->getJson($url)->assertOk()->assertJsonPath('data.totals', null);

        EventVoting::where('event_id', $event->id)->update(['show_live_totals' => true]);
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.totals.style', 'pick')
            ->assertJsonPath('data.totals.rows.0.number', '1')->assertJsonPath('data.totals.rows.0.rank', 1)->assertJsonPath('data.totals.rows.0.score', '2');
        $this->assertStringNotContainsString('participant_id', $response->getContent());

        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        $this->getJson($url)->assertJsonPath('data.totals', null);
    }

    public function test_removed_votes_are_listed_and_can_be_restored(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);

        foreach ([0, 1] as $i => $choice) {
            $this->postJson($this->voteUrl($event), ['code' => $codes[$i]['code'], 'items' => [['participant_id' => $people[$choice]->id]]])->assertCreated();
        }
        $ids = Ballot::orderBy('id')->pluck('id')->all();

        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/invalidate'), ['ballot_ids' => [$ids[0]], 'reason' => 'Duplicate'])->assertOk();

        $this->actor($admin)->getJson($this->votingUrl($event, '/removed'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0])->assertJsonPath('data.0.reason', 'Duplicate');

        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/restore'), ['ballot_ids' => [$ids[0]]])->assertOk();
        $this->actor($admin)->getJson($this->votingUrl($event, '/removed'))->assertOk()->assertJsonCount(0, 'data');

        $judge = User::factory()->judge()->create();
        $this->actor($judge)->getJson($this->votingUrl($event, '/removed'))->assertForbidden();
    }

    public function test_removing_a_vote_after_publishing_marks_the_public_version_out_of_date(): void
    {
        [$event, $people, $admin] = $this->scored(['people_choice_top' => 2]);
        $this->cast($event, $people, $admin, [2, 2, 1]);
        $this->finish($event);
        $this->publish($event, $admin, ['people_choice' => true])->assertCreated();

        $overview = "/api/v1/events/{$event->id}/results";
        $this->actor($admin)->getJson($overview)->assertJsonPath('data.publication.needs_republish', false);

        $ballot = BallotItem::where('participant_id', $people[1]->id)->value('ballot_id');
        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/invalidate'), ['ballot_ids' => [$ballot], 'reason' => 'Spam'])->assertOk();

        $this->actor($admin)->getJson($overview)->assertJsonPath('data.publication.needs_republish', true);

        // The public People's Choice did not move.
        $this->getJson($this->publicUrl($event))->assertJsonCount(2, 'data.audience.rows');
    }
}