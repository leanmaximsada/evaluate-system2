<?php

namespace Tests\Feature\Voting;

use App\Mail\VoteCodeMail;
use App\Models\Ballot;
use App\Models\BallotItem;
use App\Models\Event;
use App\Models\EventVoting;
use App\Models\VoteEmailChallenge;
use App\Models\VoterCode;
use App\Support\VoteHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesVotingFixtures;
use Tests\TestCase;

class PublicVotingTest extends TestCase
{
    use RefreshDatabase, CreatesVotingFixtures;

    private function pick(int ...$ids): array
    {
        return array_map(fn (int $id) => ['participant_id' => $id], $ids);
    }

    private function challenge(Event $event, string $email, string $code, int $attempts = 0, ?\Illuminate\Support\Carbon $expires = null): void
    {
        $email = VoteHash::email($email);

        $challenge = new VoteEmailChallenge();
        $challenge->event_id = $event->id;
        $challenge->email_hash = VoteHash::value("email:{$event->id}:{$email}");
        $challenge->code_hash = VoteHash::value("otp:{$event->id}:{$email}:{$code}");
        $challenge->attempts = $attempts;
        $challenge->expires_at = $expires ?? now()->addMinutes(10);
        $challenge->save();
    }

    public function test_the_page_reports_the_state_and_only_lists_candidates_while_open(): void
    {
        [$event] = $this->votingEvent(open: false);
        $url = $this->voteUrl($event);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.status', 'not_started')->assertJsonPath('data.mode', 'in_person')->assertJsonCount(0, 'data.participants');

        EventVoting::where('event_id', $event->id)->update(['status' => 'open']);
        $this->getJson($url)->assertJsonPath('data.status', 'open')->assertJsonCount(3, 'data.participants')->assertJsonPath('data.participants.0.number', '1');

        EventVoting::where('event_id', $event->id)->update(['status' => 'closed']);
        $this->getJson($url)->assertJsonPath('data.status', 'closed')->assertJsonCount(0, 'data.participants');
    }

    public function test_unknown_events_and_events_without_voting_look_identical(): void
    {
        $plain = Event::factory()->create();

        $missing = $this->getJson('/api/v1/public/events/NOPE-1/vote');
        $unused = $this->getJson($this->voteUrl($plain));

        $missing->assertNotFound();
        $unused->assertNotFound();
        $this->assertSame($missing->json('message'), $unused->json('message'));
    }

    public function test_a_code_records_one_vote_and_only_once(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);
        $url = $this->voteUrl($event);

        // Lowercase and without the dash still works.
        $typed = strtolower(str_replace('-', '', $codes[0]['code']));
        $this->postJson($url, ['code' => $typed, 'items' => $this->pick($people[0]->id)])
            ->assertCreated()->assertJsonPath('data.recorded', true)->assertJsonMissingPath('data.id');

        $this->assertSame(1, Ballot::count());
        $this->assertSame(1, BallotItem::count());
        $this->assertSame('used', VoterCode::where('label', $codes[0]['label'])->value('status'));

        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $this->pick($people[1]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame(1, Ballot::count());
    }

    public function test_bad_revoked_and_missing_codes_are_refused(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 1);
        $url = $this->voteUrl($event);
        $items = $this->pick($people[0]->id);

        $this->postJson($url, ['code' => 'ZZZZZ-ZZZZZ', 'items' => $items])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson($url, ['items' => $items])->assertUnprocessable()->assertJsonValidationErrors('code');

        VoterCode::where('label', $codes[0]['label'])->update(['status' => 'revoked']);
        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $items])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertSame(0, Ballot::count());
    }

    public function test_a_code_from_another_event_does_not_work(): void
    {
        [$event, $people] = $this->votingEvent();
        [$other, , $otherAdmin] = $this->votingEvent();
        $foreign = $this->makeCodes($other, $otherAdmin, 1);

        $this->postJson($this->voteUrl($event), ['code' => $foreign[0]['code'], 'items' => $this->pick($people[0]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_choices_follow_the_rules_of_the_pick_style(): void
    {
        [$event, $people, $admin] = $this->votingEvent(maxPicks: 2);
        $codes = $this->makeCodes($event, $admin, 5);
        $url = $this->voteUrl($event);

        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $this->pick($people[0]->id, $people[1]->id, $people[2]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $this->pick($people[0]->id, $people[0]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $this->pick(999999)])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => []])->assertUnprocessable()->assertJsonValidationErrors('items');

        // Failed attempts must not burn the code.
        $this->assertSame('unused', VoterCode::where('label', $codes[0]['label'])->value('status'));

        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => $this->pick($people[0]->id, $people[1]->id)])->assertCreated();
        $this->assertSame(2, BallotItem::count());
    }

    public function test_withdrawn_participants_and_other_events_participants_cannot_be_voted_for(): void
    {
        [$event, $people, $admin] = $this->votingEvent();
        [, $others] = $this->votingEvent();
        $codes = $this->makeCodes($event, $admin, 2);
        $people[2]->forceFill(['status' => 'withdrawn'])->save();

        $this->postJson($this->voteUrl($event), ['code' => $codes[0]['code'], 'items' => $this->pick($people[2]->id)])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson($this->voteUrl($event), ['code' => $codes[0]['code'], 'items' => $this->pick($others[0]->id)])->assertUnprocessable()->assertJsonValidationErrors('items');
    }

    public function test_ranked_voting_gives_three_two_and_one_points(): void
    {
        [$event, $people, $admin] = $this->votingEvent(style: 'ranked', participants: 4);
        $codes = $this->makeCodes($event, $admin, 2);

        $this->postJson($this->voteUrl($event), ['code' => $codes[0]['code'], 'items' => $this->pick($people[2]->id, $people[0]->id, $people[3]->id)])->assertCreated();

        $values = BallotItem::orderByDesc('value')->get()->mapWithKeys(fn ($i) => [$i->participant_id => $i->value])->all();
        $this->assertSame([$people[2]->id => 3, $people[0]->id => 2, $people[3]->id => 1], $values);

        $this->postJson($this->voteUrl($event), ['code' => $codes[1]['code'], 'items' => $this->pick($people[0]->id, $people[1]->id, $people[2]->id, $people[3]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
    }

    public function test_star_ratings_need_a_value_from_one_to_five(): void
    {
        [$event, $people, $admin] = $this->votingEvent(style: 'stars');
        $codes = $this->makeCodes($event, $admin, 3);
        $url = $this->voteUrl($event);

        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => [['participant_id' => $people[0]->id, 'value' => 6]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.value');
        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => [['participant_id' => $people[0]->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->postJson($url, ['code' => $codes[0]['code'], 'items' => [['participant_id' => $people[0]->id, 'value' => 5], ['participant_id' => $people[1]->id, 'value' => 2]]])
            ->assertCreated();
        $this->assertSame(7, (int) BallotItem::sum('value'));
    }

    public function test_voting_is_refused_when_it_is_not_open(): void
    {
        [$event, $people, $admin] = $this->votingEvent(open: false);
        $codes = $this->makeCodes($event, $admin, 1);
        $body = ['code' => $codes[0]['code'], 'items' => $this->pick($people[0]->id)];

        $this->postJson($this->voteUrl($event), $body)->assertUnprocessable()->assertJsonValidationErrors('voting');

        EventVoting::where('event_id', $event->id)->update(['status' => 'open', 'opens_at' => now()->addHour()]);
        $this->postJson($this->voteUrl($event), $body)->assertUnprocessable()->assertJsonValidationErrors('voting');

        EventVoting::where('event_id', $event->id)->update(['opens_at' => null, 'closes_at' => now()->subMinute()]);
        $this->postJson($this->voteUrl($event), $body)->assertUnprocessable()->assertJsonValidationErrors('voting');

        EventVoting::where('event_id', $event->id)->update(['closes_at' => null, 'status' => 'closed']);
        $this->postJson($this->voteUrl($event), $body)->assertUnprocessable()->assertJsonValidationErrors('voting');

        $this->assertSame(0, Ballot::count());
    }

    public function test_online_voting_needs_an_emailed_code(): void
    {
        [$event, $people] = $this->votingEvent('online');
        Mail::fake();

        $this->postJson($this->voteUrl($event).'/email-code', ['email' => 'Voter@Example.test'])->assertStatus(202);

        $code = '';
        Mail::assertSent(VoteCodeMail::class, function (VoteCodeMail $mail) use (&$code) {
            $code = $mail->code;

            return $mail->hasTo('voter@example.test');
        }); 
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $items = $this->pick($people[1]->id);
        $this->postJson($this->voteUrl($event), ['email' => 'voter@example.test', 'email_code' => '000000', 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('email_code');
        $this->postJson($this->voteUrl($event), ['email' => 'voter@example.test', 'email_code' => $code, 'items' => $items])->assertCreated();

        $ballot = Ballot::firstOrFail();
        $this->assertSame('email', $ballot->voter_type);
        $this->assertNull($ballot->voter_code_id);
        $this->assertStringNotContainsString('voter@example.test', json_encode($ballot->getAttributes()));
    }

    public function test_an_emailed_code_works_once_and_one_email_votes_once(): void
    {
        [$event, $people] = $this->votingEvent('online');
        $items = $this->pick($people[0]->id);

        $this->challenge($event, 'a@example.test', '111111');
        $this->postJson($this->voteUrl($event), ['email' => 'a@example.test', 'email_code' => '111111', 'items' => $items])->assertCreated();

        // The same code cannot be used again.
        $this->postJson($this->voteUrl($event), ['email' => 'a@example.test', 'email_code' => '111111', 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('email_code');

        // A fresh code for the same address (different spelling) is still the same voter.
        $this->challenge($event, ' A@Example.test ', '222222');
        $this->postJson($this->voteUrl($event), ['email' => 'A@example.test', 'email_code' => '222222', 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('voter');

        $this->assertSame(1, Ballot::count());
    }

    public function test_wrong_codes_are_limited_and_expired_codes_are_refused(): void
    {
        [$event, $people] = $this->votingEvent('online');
        $items = $this->pick($people[0]->id);
        $body = fn (string $code) => ['email' => 'b@example.test', 'email_code' => $code, 'items' => $items];

        $this->challenge($event, 'b@example.test', '123456');
        foreach (range(1, 5) as $ignored) {
            $this->postJson($this->voteUrl($event), $body('000000'))->assertUnprocessable()->assertJsonValidationErrors('email_code');
        }

        // After five wrong tries even the right code is refused.
        $this->postJson($this->voteUrl($event), $body('123456'))->assertUnprocessable()->assertJsonValidationErrors('email_code');

        $this->challenge($event, 'c@example.test', '654321', 0, now()->subMinute());
        $this->postJson($this->voteUrl($event), ['email' => 'c@example.test', 'email_code' => '654321', 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('email_code');

        $this->assertSame(0, Ballot::count());
    }

    public function test_the_human_check_guards_the_email_code_request(): void
    {
        [$event] = $this->votingEvent('online');
        Mail::fake();
        config(['services.turnstile.secret' => 'test-secret']);
        Http::fakeSequence('challenges.cloudflare.com/*')->push(['success' => false])->push(['success' => true]);
        $url = $this->voteUrl($event).'/email-code';

        // No token at all.
        $this->postJson($url, ['email' => 'a@example.test'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        // A token that Cloudflare rejects.
        $this->postJson($url, ['email' => 'b@example.test', 'turnstile_token' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('captcha');
        Mail::assertNothingSent();

        // A token that Cloudflare accepts.
        $this->postJson($url, ['email' => 'c@example.test', 'turnstile_token' => 'good'])->assertStatus(202);
        Mail::assertSentCount(1);
    }

    public function test_requesting_codes_is_rate_limited_per_address(): void
    {
        [$event] = $this->votingEvent('online');
        Mail::fake();
        $url = $this->voteUrl($event).'/email-code';

        $this->postJson($url, ['email' => 'spam@example.test'])->assertStatus(202);
        $this->postJson($url, ['email' => 'spam@example.test'])->assertStatus(429);
        $this->postJson($url, ['email' => 'other@example.test'])->assertStatus(202);
    }

    public function test_each_mode_only_accepts_its_own_way_of_voting(): void
    {
        [$inPerson] = $this->votingEvent();
        Mail::fake();
        $this->postJson($this->voteUrl($inPerson).'/email-code', ['email' => 'a@example.test'])->assertUnprocessable()->assertJsonValidationErrors('voting');

        [$online, $people] = $this->votingEvent('online');
        $this->postJson($this->voteUrl($online), ['code' => 'ABCDE-FGHJK', 'items' => $this->pick($people[0]->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }
}