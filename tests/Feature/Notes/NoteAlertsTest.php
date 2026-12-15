<?php

use App\Features\Notes;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\NoteRecipient;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\Notes\NoteDrainer;
use App\Support\Push\PushResult;
use App\Support\Push\PushSender;
use App\Support\Push\PushStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/London'));
    Mail::fake();

    $this->push = new class implements PushSender
    {
        /** @var list<array<string, string>> */
        public array $sent = [];

        public bool $ready = true;

        public function status(): PushStatus
        {
            return new PushStatus(true, $this->ready, $this->ready ? null : 'no keys');
        }

        public function send(Collection $devices, array $payload): PushResult
        {
            $this->sent[] = $payload;

            return new PushResult(accepted: $devices->count());
        }
    };
    app()->instance(PushSender::class, $this->push);

    $this->charlie = User::factory()->create(['name' => 'Charlie Casman']);
    $this->sam = User::factory()->create(['name' => 'Sam']);
    Feature::for([$this->charlie, $this->sam])->activate(Notes::class);
    $crew = Crew::create(['name' => 'Home']);
    $crew->members()->create(['user_id' => $this->charlie->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $crew->members()->create(['user_id' => $this->sam->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);

    $endpoint = 'https://web.push.apple.com/sam';
    $this->sam->devices()->create([
        'name' => 'iPhone',
        'endpoint_hash' => UserDevice::hashEndpoint($endpoint),
        'push_subscription' => ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'x', 'auth' => 'y']],
    ]);
});

function leaveSamANote(string $body = 'The secret is in the fridge'): void
{
    test()->actingAs(test()->charlie)->post('/notes', ['recipients' => [test()->sam->id], 'paper' => 'lemon', 'body' => $body])->assertSessionHasNoErrors();
}

function drainNotes(): array
{
    return app(NoteDrainer::class)->drain(CarbonImmutable::now('UTC'));
}

it('pushes who, never what — and never emails', function () {
    leaveSamANote();

    expect(drainNotes()['sent'])->toBe(1)
        ->and($this->push->sent)->toBe([['title' => 'Offing', 'body' => 'Charlie left you a note.', 'url' => '/notes', 'tag' => "notes-from-{$this->charlie->id}"]])
        ->and(json_encode($this->push->sent))->not->toContain('fridge');

    Mail::assertNothingOutgoing();
});

it('folds several notes into one alert, then stays quiet for ten minutes', function () {
    leaveSamANote('one');
    leaveSamANote('two');
    leaveSamANote('three');

    expect(drainNotes())->toMatchArray(['sent' => 3])
        ->and($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]['body'])->toBe('Charlie left you 3 notes.');

    $this->travel(5)->minutes();
    leaveSamANote('four');
    expect(drainNotes())->toMatchArray(['skipped' => 1])->and($this->push->sent)->toHaveCount(1);

    $this->travel(11)->minutes();
    leaveSamANote('five');
    drainNotes();
    expect($this->push->sent)->toHaveCount(2)->and($this->push->sent[1]['body'])->toBe('Charlie left you 5 notes.');
});

it('skips when it no longer makes sense', function (Closure $change, string $reason) {
    leaveSamANote();
    $change($this);

    expect(drainNotes()['skipped'])->toBe(1)
        ->and(OutboxMessage::where('kind', 'note')->sole()->last_error)->toContain($reason)
        ->and($this->push->sent)->toBe([]);
})->with([
    'already seen in the app' => [fn ($t) => $t->actingAs($t->sam)->get('/dashboard'), 'Already seen'],
    'dismissed' => [fn ($t) => NoteRecipient::query()->update(['dismissed_at' => now()]), 'Already seen'],
    'deleted for everyone' => [fn ($t) => $t->actingAs($t->charlie)->delete('/notes/'.NoteRecipient::sole()->note_id), 'deleted'],
    'alerts switched off' => [fn ($t) => $t->sam->forceFill(['note_alerts' => false])->save(), 'turned off'],
    'flag switched off' => [fn ($t) => Feature::for($t->sam)->deactivate(Notes::class), 'turned off'],
    'no device' => [fn ($t) => $t->sam->devices()->delete(), 'No device'],
    'push not set up here' => [fn ($t) => $t->push->ready = false, 'Push unavailable'],
    'an hour late' => [fn ($t) => $t->travel(61)->minutes(), 'Too late'],
]);

it('is labelled "Note" in the admin outbox, with nothing else', function () {
    leaveSamANote();

    expect(OutboxMessage::where('kind', 'note')->sole()->payload)->toBe(['note_recipient_id' => NoteRecipient::sole()->id]);
});
