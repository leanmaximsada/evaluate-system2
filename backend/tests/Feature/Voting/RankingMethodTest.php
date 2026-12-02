<?php

namespace Tests\Feature\Voting;

use App\Broadcasting\VotingChannel;
use App\Enums\EventStatus;
use App\Events\VotingUpdated;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\Participant;
use App\Models\User;
use App\Services\VotingService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event as EventFacade;
use Tests\Concerns\CreatesVotingFixtures;
use Tests\TestCase;

class RankingMethodTest extends TestCase
{
    use RefreshDatabase, CreatesVotingFixtures;

    private function actor(User $user): static
    {
        return $this->spa()->actingAs($user, 'sanctum');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(['enabled' => true, 'mode' => 'in_person', 'style' => 'pick', 'max_picks' => 1, 'opens_at' => null, 'closes_at' => null], $overrides);
    }

    /** @param list<int> $choices index into $people, one ballot each */
    private function cast(Event $event, Collection $people, User $admin, array $choices): void
    {
        $codes = app(VotingService::class)->generateCodes($event, count($choices), 'T'.random_int(1, 99999), $admin);

        foreach ($choices as $i => $choice) {
            $this->postJson($this->voteUrl($event), ['code' => $codes[$i]['code'], 'items' => [['participant_id' => $people[$choice]->id]]])->assertCreated();
        }
    }

    public function test_the_method_is_saved_and_the_share_is_checked_only_when_combined(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->create();
        $url = $this->votingUrl($event);

        $this->actor($admin)->getJson($url)->assertJsonPath('data.ranking_method', 'judges');

        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'audience', 'mix_audience_percent' => 40]))
            ->assertOk()->assertJsonPath('data.ranking_method', 'audience')->assertJsonPath('data.mix_audience_percent', 0);

        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'combined', 'mix_audience_percent' => 30]))
            ->assertOk()->assertJsonPath('data.ranking_method', 'combined')->assertJsonPath('data.mix_audience_percent', 30);

        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'combined', 'mix_audience_percent' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors('mix_audience_percent');
        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'combined', 'mix_audience_percent' => 100]))
            ->assertUnprocessable()->assertJsonValidationErrors('mix_audience_percent');
        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'coin-toss']))
            ->assertUnprocessable()->assertJsonValidationErrors('ranking_method');

        $this->actor($admin)->putJson($url, $this->payload(['ranking_method' => 'judges', 'mix_audience_percent' => 30]))
            ->assertOk()->assertJsonPath('data.ranking_method', 'judges')->assertJsonPath('data.mix_audience_percent', 0);
    }

    public function test_an_older_event_with_a_share_counts_as_combined(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);
        EventVoting::where('event_id', $event->id)->update(['mix_audience_percent' => 25, 'ranking_method' => 'judges']);

        $this->actor($admin)->getJson($this->votingUrl($event))
            ->assertJsonPath('data.ranking_method', 'combined')->assertJsonPath('data.mix_audience_percent', 25);
    }

    public function test_the_method_is_frozen_once_voting_has_opened(): void
    {
        [$event, , $admin] = $this->votingEvent();

        $this->actor($admin)->putJson($this->votingUrl($event), $this->payload(['ranking_method' => 'audience']))
            ->assertUnprocessable()->assertJsonValidationErrors('voting');
    }

    public function test_an_audience_only_event_can_start_without_judges_or_a_form(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->withStatus(EventStatus::Upcoming)->create();
        Participant::factory()->create(['event_id' => $event->id, 'presentation_order' => 1]);
        $status = "/api/v1/events/{$event->id}/status";

        // Without audience voting it still needs judges.
        $this->actor($admin)->patchJson($status, ['status' => 'in_progress'])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->actor($admin)->putJson($this->votingUrl($event), $this->payload(['ranking_method' => 'audience']))->assertOk();
        $this->actor($admin)->patchJson($status, ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.status', 'in_progress');

        // Combined mode still needs judges.
        $other = Event::factory()->withStatus(EventStatus::Upcoming)->create();
        Participant::factory()->create(['event_id' => $other->id, 'presentation_order' => 1]);
        $this->actor($admin)->putJson($this->votingUrl($other), $this->payload(['ranking_method' => 'combined', 'mix_audience_percent' => 30]))->assertOk();
        $this->actor($admin)->patchJson("/api/v1/events/{$other->id}/status", ['status' => 'in_progress'])->assertUnprocessable();
    }

    public function test_an_event_that_started_without_judges_cannot_switch_back_to_judges(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->withStatus(EventStatus::Upcoming)->create();
        Participant::factory()->create(['event_id' => $event->id, 'presentation_order' => 1]);

        $this->actor($admin)->putJson($this->votingUrl($event), $this->payload(['ranking_method' => 'audience']))->assertOk();
        $this->actor($admin)->patchJson("/api/v1/events/{$event->id}/status", ['status' => 'in_progress'])->assertOk();

        $this->actor($admin)->putJson($this->votingUrl($event), $this->payload(['ranking_method' => 'judges']))
            ->assertUnprocessable()->assertJsonValidationErrors('voting');
    }

    public function test_an_audience_only_event_is_ranked_and_published_by_votes_alone(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        EventVoting::where('event_id', $event->id)->update(['ranking_method' => 'audience']);
        $this->cast($event, $people, $admin, [1, 1, 0]);

        $overview = "/api/v1/events/{$event->id}/results";

        $this->actor($admin)->getJson("{$overview}/preview")->assertOk()
            ->assertJsonPath('data.ranking_mix.judges', 0)->assertJsonPath('data.ranking_mix.audience', 100)
            ->assertJsonPath('data.rows.0.number', '2')->assertJsonPath('data.rows.0.rank', 1)->assertJsonPath('data.rows.0.score', '2')
            ->assertJsonPath('data.rows.1.number', '1')->assertJsonPath('data.rows.1.rank', 2)
            ->assertJsonPath('data.checks.incomplete_evaluations', 0)
            ->assertJsonPath('data.checks.ranking_method', 'audience');
            

        // Publishing needs the event completed and voting closed.
        $this->actor($admin)->postJson("{$overview}/publish", ['visibility' => 'rank_and_score', 'confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('event');

        $event->forceFill(['status' => EventStatus::Completed])->save();
        $this->actor($admin)->postJson("{$overview}/publish", ['visibility' => 'rank_and_score', 'confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('voting');

        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        $this->actor($admin)->postJson("{$overview}/publish", ['visibility' => 'rank_and_score', 'confirm' => true])->assertCreated();

        $this->getJson("/api/v1/public/events/{$event->code}/results")->assertOk()
            ->assertJsonPath('data.rows.0.number', '2')->assertJsonPath('data.rows.0.score', '2')
            ->assertJsonPath('data.ranking_mix.audience', 100);
    }

    public function test_an_audience_only_event_cannot_publish_without_votes(): void
    {
        [$event, , $admin] = $this->votingEvent();
        EventVoting::where('event_id', $event->id)->update(['ranking_method' => 'audience', 'status' => 'closed']);
        $event->forceFill(['status' => EventStatus::Completed])->save();

        $this->actor($admin)->postJson("/api/v1/events/{$event->id}/results/publish", ['visibility' => 'rank_and_score', 'confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('results');
    }

    public function test_the_csv_export_follows_the_audience_ranking(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        EventVoting::where('event_id', $event->id)->update(['ranking_method' => 'audience']);
        $this->cast($event, $people, $admin, [2, 2]);

        $csv = $this->actor($admin)->get("/api/v1/events/{$event->id}/results/export?format=csv")->assertOk()->streamedContent();

        $this->assertStringContainsString('1,3,', $csv);
    }

    public function test_casting_a_vote_tells_administrators_in_real_time(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 1);
        EventFacade::fake([VotingUpdated::class]);

        $this->postJson($this->voteUrl($event), ['code' => $codes[0]['code'], 'items' => [['participant_id' => $people[0]->id]]])->assertCreated();

        EventFacade::assertDispatched(VotingUpdated::class, fn (VotingUpdated $e) => $e->eventId === $event->id);
    }

    public function test_a_refused_vote_and_other_events_do_not_announce_anything(): void
    {
        [$event, $people] = $this->votingEvent();
        EventFacade::fake([VotingUpdated::class]);

        $this->postJson($this->voteUrl($event), ['code' => 'ZZZZZ-ZZZZZ', 'items' => [['participant_id' => $people[0]->id]]])->assertUnprocessable();

        EventFacade::assertNotDispatched(VotingUpdated::class);
    }

    public function test_opening_closing_and_codes_also_announce(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);
        EventFacade::fake([VotingUpdated::class]);

        $this->actor($admin)->postJson($this->votingUrl($event, '/codes'), ['count' => 2, 'batch' => 'A'])->assertCreated();
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertOk();
        $this->actor($admin)->postJson($this->votingUrl($event, '/close'))->assertOk();

        EventFacade::assertDispatchedTimes(VotingUpdated::class, 3);
    }

    public function test_the_signal_uses_a_private_channel_and_carries_no_vote_data(): void
    {
        $e = new VotingUpdated(7);

        $channels = $e->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame('private-events.7.voting', $channels[0]->name);
        $this->assertSame('voting.updated', $e->broadcastAs());
        $this->assertSame(['event_id', 'at'], array_keys($e->broadcastWith()));
    }

    public function test_only_event_managers_can_join_the_voting_channel(): void
    {
        [$event] = $this->votingEvent();
        $channel = new VotingChannel();

        $this->assertTrue($channel->join(User::factory()->admin()->create(), $event->id));
        $this->assertTrue($channel->join(User::factory()->superAdmin()->create(), $event->id));
        $this->assertFalse($channel->join(User::factory()->judge()->create(), $event->id));
        $this->assertFalse($channel->join(User::factory()->admin()->inactive()->create(), $event->id));
        $this->assertFalse($channel->join(User::factory()->admin()->create(), 999999));
    }

    public function test_the_turnout_numbers_include_votes_from_the_last_minute(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $this->cast($event, $people, $admin, [0, 1]);

        $this->actor($admin)->getJson($this->votingUrl($event))
            ->assertJsonPath('data.ballots.valid', 2)->assertJsonPath('data.ballots.last_minute', 2);
    }
}