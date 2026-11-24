<?php

namespace Tests\Feature\Voting;

use App\Enums\EventStatus;
use App\Models\Ballot;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\User;
use App\Models\VoterCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesVotingFixtures;
use Tests\TestCase;

class VotingAdminTest extends TestCase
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

    public function test_permissions(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);
        $url = $this->votingUrl($event);

        $this->getJson($url)->assertUnauthorized();

        $judge = User::factory()->judge()->create();
        $this->actor($judge)->getJson($url)->assertForbidden();
        $this->actor($judge)->putJson($url, $this->payload())->assertForbidden();
        $this->actor($judge)->postJson($this->votingUrl($event, '/codes'), ['count' => 1, 'batch' => 'A'])->assertForbidden();

        $this->actor($admin)->getJson($url)->assertOk();
    }

    public function test_an_event_without_voting_reports_safe_defaults(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->create();

        $this->actor($admin)->getJson($this->votingUrl($event))
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.mode', 'in_person')
            ->assertJsonPath('data.style', 'pick')
            ->assertJsonPath('data.public_status', 'not_started')
            ->assertJsonPath('data.codes.total', 0);
    }

    public function test_the_rules_are_saved_and_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->create();
        $url = $this->votingUrl($event);

        $this->actor($admin)->putJson($url, $this->payload(['mode' => 'online', 'style' => 'stars', 'max_picks' => 3]))
            ->assertOk()->assertJsonPath('data.mode', 'online')->assertJsonPath('data.style', 'stars')->assertJsonPath('data.enabled', true);

        $this->actor($admin)->putJson($url, $this->payload(['mode' => 'carrier-pigeon']))->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->actor($admin)->putJson($url, $this->payload(['style' => 'dice']))->assertUnprocessable()->assertJsonValidationErrors('style');
        $this->actor($admin)->putJson($url, $this->payload(['max_picks' => 0]))->assertUnprocessable()->assertJsonValidationErrors('max_picks');
        $this->actor($admin)->putJson($url, $this->payload(['max_picks' => 11]))->assertUnprocessable()->assertJsonValidationErrors('max_picks');
        $this->actor($admin)->putJson($url, $this->payload(['opens_at' => '2030-01-02T10:00:00Z', 'closes_at' => '2030-01-02T09:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('closes_at');

        $this->assertDatabaseHas('audit_logs', ['action' => 'voting.settings_updated', 'user_id' => $admin->id]);
    }

    public function test_voting_cannot_open_until_it_is_ready(): void
    {
        [$event, $people, $admin] = $this->votingEvent(participants: 1, open: false);

        // Fewer than two participants.
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertUnprocessable()->assertJsonValidationErrors('voting');

        \App\Models\Participant::factory()->create(['event_id' => $event->id, 'number' => '9', 'presentation_order' => 9]);

        // In-person mode needs codes first.
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertUnprocessable()->assertJsonValidationErrors('voting');

        $this->makeCodes($event, $admin, 2);

        // The event must be upcoming or in progress.
        $event->forceFill(['status' => EventStatus::Draft])->save();
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertUnprocessable()->assertJsonValidationErrors('voting');
        $event->forceFill(['status' => EventStatus::InProgress])->save();

        // A closing time in the past.
        EventVoting::where('event_id', $event->id)->update(['closes_at' => now()->subHour()]);
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertUnprocessable()->assertJsonValidationErrors('voting');
        EventVoting::where('event_id', $event->id)->update(['closes_at' => null]);

        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))
            ->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.public_status', 'open')->assertJsonPath('data.rules_locked', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'voting.opened']);
    }

    public function test_the_rules_are_frozen_once_voting_has_opened_but_the_closing_time_can_move(): void
    {
        [$event, , $admin] = $this->votingEvent();
        $url = $this->votingUrl($event);

        $this->actor($admin)->putJson($url, $this->payload(['style' => 'stars']))->assertUnprocessable()->assertJsonValidationErrors('voting');
        $this->actor($admin)->putJson($url, $this->payload(['mode' => 'online']))->assertUnprocessable()->assertJsonValidationErrors('voting');
        $this->actor($admin)->putJson($url, $this->payload(['enabled' => false]))->assertUnprocessable()->assertJsonValidationErrors('voting');

        $this->actor($admin)->putJson($url, $this->payload(['closes_at' => now()->addDay()->toIso8601String()]))->assertOk();
    }

    public function test_voting_can_be_closed_and_opened_again(): void
    {
        [$event, , $admin] = $this->votingEvent();
        $this->makeCodes($event, $admin, 1);

        $this->actor($admin)->postJson($this->votingUrl($event, '/close'))->assertOk()->assertJsonPath('data.public_status', 'closed');
        $this->actor($admin)->postJson($this->votingUrl($event, '/close'))->assertUnprocessable()->assertJsonValidationErrors('voting');
        $this->actor($admin)->postJson($this->votingUrl($event, '/open'))->assertOk()->assertJsonPath('data.public_status', 'open');
    }

    public function test_codes_are_returned_once_and_only_their_hash_is_stored(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);

        $response = $this->actor($admin)->postJson($this->votingUrl($event, '/codes'), ['count' => 3, 'batch' => 'Row A'])
            ->assertCreated()->assertJsonCount(3, 'data.codes')->assertJsonPath('data.codes.0.label', 'V0001')->assertJsonPath('data.codes.2.label', 'V0003');

        $first = $response->json('data.codes.0.code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $first);

        $stored = VoterCode::where('label', 'V0001')->firstOrFail();
        $this->assertSame(64, strlen($stored->code_hash));
        $this->assertStringNotContainsString(str_replace('-', '', $first), json_encode($stored->getAttributes()));

        $list = $this->actor($admin)->getJson($this->votingUrl($event, '/codes'))->assertOk()->assertJsonCount(3, 'data');
        $this->assertStringNotContainsString($first, $list->getContent());
        $this->assertStringNotContainsString('code_hash', $list->getContent());

        $this->actor($admin)->postJson($this->votingUrl($event, '/codes'), ['count' => 2, 'batch' => 'Row B'])
            ->assertCreated()->assertJsonPath('data.codes.0.label', 'V0004');
        $this->assertDatabaseHas('audit_logs', ['action' => 'voting.codes_generated']);
    }

    public function test_code_generation_is_validated_and_limited_to_in_person_voting(): void
    {
        [$event, , $admin] = $this->votingEvent(open: false);
        $url = $this->votingUrl($event, '/codes');

        $this->actor($admin)->postJson($url, ['count' => 0, 'batch' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('count');
        $this->actor($admin)->postJson($url, ['count' => 501, 'batch' => 'A'])->assertUnprocessable()->assertJsonValidationErrors('count');
        $this->actor($admin)->postJson($url, ['count' => 5])->assertUnprocessable()->assertJsonValidationErrors('batch');

        [$online, , $onlineAdmin] = $this->votingEvent('online', open: false);
        $this->actor($onlineAdmin)->postJson($this->votingUrl($online, '/codes'), ['count' => 2, 'batch' => 'A'])
            ->assertUnprocessable()->assertJsonValidationErrors('voting');

        $this->assertSame(0, VoterCode::count());
    }

    public function test_an_unused_code_can_be_revoked_but_a_used_one_cannot(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);

        $unused = VoterCode::where('label', $codes[0]['label'])->firstOrFail();
        $this->actor($admin)->postJson($this->votingUrl($event, "/codes/{$unused->id}/revoke"))->assertOk()->assertJsonPath('data.status', 'revoked');

        $this->postJson($this->voteUrl($event), ['code' => $codes[1]['code'], 'items' => [['participant_id' => $people[0]->id]]])->assertCreated();
        $used = VoterCode::where('label', $codes[1]['label'])->firstOrFail();
        $this->actor($admin)->postJson($this->votingUrl($event, "/codes/{$used->id}/revoke"))->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_a_code_cannot_be_reached_through_another_event(): void
    {
        [$event, , $admin] = $this->votingEvent();
        [$other] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 1);
        $code = VoterCode::where('label', $codes[0]['label'])->where('event_id', $event->id)->firstOrFail();

        $this->actor($admin)->postJson($this->votingUrl($other, "/codes/{$code->id}/revoke"))->assertNotFound();
        $this->assertSame('unused', $code->fresh()->status);
    }

    public function test_suspicious_devices_can_be_reviewed_invalidated_and_restored(): void
    {
        [$event, $people, $admin] = $this->votingEvent('online');

        // Three ballots from the same device: the online threshold.
        foreach (range(1, 3) as $i) {
            $ballot = new Ballot();
            $ballot->event_id = $event->id;
            $ballot->voter_type = 'email';
            $ballot->voter_key = "key-{$i}";
            $ballot->device_hash = str_repeat('a', 64);
            $ballot->status = 'valid';
            $ballot->save();
        }

        $review = $this->actor($admin)->getJson($this->votingUrl($event, '/review'))
            ->assertOk()->assertJsonPath('data.threshold', 3)->assertJsonCount(1, 'data.clusters')->assertJsonPath('data.clusters.0.count', 3);
        $ids = $review->json('data.clusters.0.ballot_ids');

        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/invalidate'), ['ballot_ids' => $ids])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/invalidate'), ['ballot_ids' => $ids, 'reason' => 'One phone, many votes'])
            ->assertOk()->assertJsonPath('data.changed', 3);

        $this->assertSame(0, Ballot::where('status', 'valid')->count());
        $this->actor($admin)->getJson($this->votingUrl($event, '/review'))->assertJsonCount(0, 'data.clusters');

        $this->actor($admin)->postJson($this->votingUrl($event, '/ballots/restore'), ['ballot_ids' => [$ids[0]]])->assertOk()->assertJsonPath('data.changed', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'voting.ballots_invalidated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'voting.ballots_restored']);
    }
}