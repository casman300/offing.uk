<?php

use App\Features\Notes;
use App\Models\AuditLog;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Note;
use App\Models\NoteRecipient;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Notes\Retention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/London'));
});

function scribbler(string $name, bool $flag = true): User
{
    $user = User::factory()->create(['name' => $name, 'timezone' => 'Europe/London']);

    if ($flag) {
        Feature::for($user)->activate(Notes::class);
    }

    return $user;
}

/** A crew with these accounts aboard (first is captain). */
function aboard(string $name, User ...$users): Crew
{
    $crew = Crew::create(['name' => $name]);

    foreach ($users as $i => $user) {
        $crew->members()->create(['user_id' => $user->id, 'role' => $i === 0 ? CrewMember::CAPTAIN : CrewMember::CREW, 'joined_at' => now()]);
    }

    return $crew;
}

function squiggle(): string
{
    return json_encode(['v' => 1, 'strokes' => [['ink' => 'blue', 'size' => 'm', 'p' => false, 'pts' => [100, 100, 50, 20, 50, -20]]]]);
}

/** Charlie and Sam in Home, with a note from Charlie to Sam. */
function noteFor(User $from, User $to, array $data = []): NoteRecipient
{
    test()->actingAs($from)->post('/notes', $data + ['recipients' => [$to->id], 'paper' => 'lemon', 'body' => 'Fed the cat'])->assertRedirect('/notes');

    return NoteRecipient::query()->where('recipient_user_id', $to->id)->latest('id')->firstOrFail();
}

describe('access', function () {
    it('is behind the notes flag', function () {
        $this->actingAs(scribbler('Off', false))->get('/notes')->assertNotFound();
        $this->actingAs(scribbler('Off', false))->get('/notes/new')->assertNotFound();
        $this->actingAs(scribbler('On'))->get('/notes')->assertOk();
    });

    it('shows a note only to its sender and recipients', function () {
        [$charlie, $sam, $alex] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex')];
        aboard('Home', $charlie, $sam, $alex);
        $copy = noteFor($charlie, $sam);

        $this->actingAs($sam)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 1)->where('received.0.body', 'Fed the cat'));
        $this->actingAs($charlie)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 0)->has('sent', 1));
        $this->actingAs($alex)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 0)->has('sent', 0));

        // Someone else's copy, or a note they didn't send: always a 404.
        $this->actingAs($alex)->patch("/notes/received/{$copy->id}/keep")->assertNotFound();
        $this->actingAs($charlie)->patch("/notes/received/{$copy->id}/keep")->assertNotFound();
        $this->actingAs($alex)->delete("/notes/{$copy->note_id}")->assertNotFound();
        $this->actingAs($sam)->delete("/notes/{$copy->note_id}")->assertNotFound();
    });
});

describe('who you can leave a note for', function () {
    it('lists crewmates with accounts and the flag — not passengers, not yourself', function () {
        [$charlie, $sam, $alex, $off] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex'), scribbler('Nope', false)];
        $home = aboard('Home', $charlie, $sam, $off);
        aboard('D&D', $charlie, $alex);
        $home->members()->create(['person_id' => $home->people()->create(['name' => 'Alfie'])->id, 'role' => CrewMember::PASSENGER, 'joined_at' => now()]);
        scribbler('Stranger');

        $this->actingAs($charlie)->get('/notes/new')->assertInertia(fn (Assert $page) => $page
            ->where('crewmates', [['id' => $alex->id, 'name' => 'Alex'], ['id' => $sam->id, 'name' => 'Sam']])
            ->where('crews', [['id' => $home->id + 1, 'name' => 'D&D', 'members' => [$alex->id]], ['id' => $home->id, 'name' => 'Home', 'members' => [$sam->id]]]));
    });

    it('refuses anyone else', function () {
        [$charlie, $sam, $stranger, $off] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Stranger'), scribbler('Off', false)];
        aboard('Home', $charlie, $sam, $off);

        foreach ([$stranger->id, $off->id, $charlie->id] as $id) {
            $this->actingAs($charlie)->post('/notes', ['recipients' => [$id], 'paper' => 'lemon', 'body' => 'Hi'])->assertSessionHasErrors('recipients.0');
        }

        expect(Note::count())->toBe(0);
    });

    it('stops at ten recipients', function () {
        $charlie = scribbler('Charlie');
        $mates = collect(range(1, 11))->map(fn ($i) => scribbler("Mate {$i}"));
        aboard('Big', $charlie, ...$mates->all());

        $this->actingAs($charlie)->post('/notes', ['recipients' => $mates->pluck('id')->all(), 'paper' => 'lemon', 'body' => 'Hi all'])->assertSessionHasErrors('recipients');
        $this->actingAs($charlie)->post('/notes', ['recipients' => $mates->take(10)->pluck('id')->all(), 'paper' => 'lemon', 'body' => 'Hi all'])->assertSessionHasNoErrors();
        expect(NoteRecipient::count())->toBe(10);
    });

    it('needs a crew in common when the note is sent, not afterwards', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        $home = aboard('Home', $charlie, $sam);
        $copy = noteFor($charlie, $sam);

        $home->membershipOf($sam)?->leave();

        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => 'Again'])->assertSessionHasErrors('recipients.0');
        $this->actingAs($sam)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 1)->where('received.0.id', $copy->id));
    });
});

describe('leaving a note', function () {
    it('stores a drawing canonically, encrypted, with an audit row that holds no content', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);

        $copy = noteFor($charlie, $sam, ['sketch' => json_encode(json_decode(squiggle())), 'body' => '  Fed the cat  ', 'alt_text' => 'a fish', 'paper' => 'mint']);
        $note = $copy->note;

        expect($note->sketch)->toBe(squiggle())
            ->and($note->body)->toBe('Fed the cat')
            ->and($note->alt_text)->toBe('a fish')
            ->and($note->paper)->toBe('mint');

        $raw = DB::table('notes')->first();
        expect($raw->body)->not->toContain('Fed the cat')
            ->and($raw->sketch)->not->toContain('blue')
            ->and($raw->alt_text)->not->toContain('fish');

        $audit = AuditLog::where('action', 'note.sent')->sole();
        expect($audit->meta)->toBe(['recipients' => [$sam->id], 'has_sketch' => true, 'has_body' => true, 'via' => 'app'])
            ->and(json_encode($audit->meta))->not->toContain('cat');
    });

    it('needs a drawing or some words', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);

        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => '   '])->assertSessionHasErrors('body');
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'sketch' => json_encode(['v' => 1, 'strokes' => []])])->assertSessionHasErrors('body');
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'sketch' => 'junk'])->assertSessionHasErrors('sketch');
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'tartan', 'body' => 'Hi'])->assertSessionHasErrors('paper');
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => str_repeat('a', 281)])->assertSessionHasErrors('body');

        expect(Note::count())->toBe(0);
    });

    it('drops alt text when there is no drawing', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);

        expect(noteFor($charlie, $sam, ['alt_text' => 'nothing to describe'])->note->alt_text)->toBeNull();
    });

    it('queues one content-free alert per recipient', function () {
        [$charlie, $sam, $alex] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex')];
        aboard('Home', $charlie, $sam, $alex);

        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id, $alex->id], 'paper' => 'lemon', 'body' => 'Secret words']);

        $alerts = OutboxMessage::where('kind', OutboxMessage::KIND_NOTE)->get();
        expect($alerts)->toHaveCount(2)
            ->and($alerts->pluck('user_id')->sort()->values()->all())->toBe(collect([$sam->id, $alex->id])->sort()->values()->all())
            ->and(array_keys($alerts->first()->payload))->toBe(['note_recipient_id'])
            ->and($alerts->toJson())->not->toContain('Secret');
    });

    it('rate-limits floods', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);

        foreach (range(1, Note::HOURLY_PER_RECIPIENT) as $i) {
            $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => "Note {$i}"])->assertSessionHasNoErrors();
        }
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => 'One more'])->assertSessionHasErrors('recipients');

        Note::query()->update(['created_at' => now()->subHours(2)]);
        NoteRecipient::query()->update(['created_at' => now()->subHours(2)]);
        foreach (range(1, Note::DAILY_LIMIT - Note::HOURLY_PER_RECIPIENT) as $i) {
            Note::create(['sender_user_id' => $charlie->id, 'body' => 'x', 'paper' => 'lemon']);
        }
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => 'One more'])->assertSessionHasErrors('recipients');
    });
});

describe('keep and dismiss — never done', function () {
    it('keeps, dismisses, restores and forgets your own copy only', function () {
        [$charlie, $sam, $alex] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex')];
        aboard('Home', $charlie, $sam, $alex);
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id, $alex->id], 'paper' => 'lemon', 'body' => 'Hi both']);
        $sams = NoteRecipient::where('recipient_user_id', $sam->id)->sole();

        $this->actingAs($sam)->patch("/notes/received/{$sams->id}/keep");
        expect($sams->fresh()->kept_at)->not->toBeNull();

        $this->actingAs($sam)->patch("/notes/received/{$sams->id}/dismiss");
        expect($sams->fresh())->kept_at->toBeNull()->dismissed_at->not->toBeNull();

        $this->actingAs($sam)->patch("/notes/received/{$sams->id}/restore");
        expect($sams->fresh()->dismissed_at)->toBeNull();

        $this->actingAs($sam)->delete("/notes/received/{$sams->id}");
        expect(NoteRecipient::find($sams->id))->toBeNull()
            ->and(NoteRecipient::where('recipient_user_id', $alex->id)->exists())->toBeTrue()
            ->and(Note::count())->toBe(1);
    });

    it('sends the sender a heart, and nothing about whether it was seen', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);
        $copy = noteFor($charlie, $sam);

        $this->actingAs($sam)->get('/notes');
        $this->actingAs($sam)->patch("/notes/received/{$copy->id}/heart", ['on' => true]);

        $this->actingAs($charlie)->get('/notes')->assertInertia(fn (Assert $page) => $page
            ->where('sent.0.to', [['name' => 'Sam', 'hearted' => true]]));
    });

    it('has no columns a note could be "due" or "done" by', function () {
        expect(Schema::getColumnListing('notes'))->toEqualCanonicalizing(['id', 'sender_user_id', 'sketch', 'body', 'alt_text', 'paper', 'via', 'created_at'])
            ->and(Schema::getColumnListing('note_recipients'))->toEqualCanonicalizing(['id', 'note_id', 'recipient_user_id', 'seen_at', 'kept_at', 'dismissed_at', 'hidden_at', 'reaction', 'created_at']);
    });

    it('lets the sender delete a note for everyone', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);
        $copy = noteFor($charlie, $sam);

        $this->actingAs($charlie)->delete("/notes/{$copy->note_id}")->assertRedirect();

        expect(Note::count())->toBe(0)->and(NoteRecipient::count())->toBe(0)
            ->and(AuditLog::where('action', 'note.deleted_for_everyone')->sole()->meta)->toBe(['note_id' => $copy->note_id, 'recipients' => 1]);
    });
});

describe('the dashboard', function () {
    it('shows new notes and clears the new-note dot', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);
        $copy = noteFor($charlie, $sam);

        $this->actingAs($sam)->get('/notes/new')->assertInertia(fn (Assert $page) => $page->where('notesUnseen', true));
        $this->actingAs($sam)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->has('notes.new', 1)
            ->where('notes.new.0.from.name', 'Charlie')
            ->where('notesUnseen', false));

        expect($copy->fresh()->seen_at)->not->toBeNull();
    });

    it('has no notes section without the flag', function () {
        $this->actingAs(scribbler('Off', false))->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('notes', null));
    });
});

describe('mute', function () {
    it('hides notes from a muted sender quietly, with no alert', function () {
        [$charlie, $sam] = [scribbler('Charlie'), scribbler('Sam')];
        aboard('Home', $charlie, $sam);

        $this->actingAs($sam)->post('/notes/mutes', ['user_id' => $charlie->id])->assertRedirect();
        expect(AuditLog::where('action', 'note.muted')->exists())->toBeTrue();

        // Charlie sees exactly what they'd see otherwise.
        $this->actingAs($charlie)->post('/notes', ['recipients' => [$sam->id], 'paper' => 'lemon', 'body' => 'Hello?'])
            ->assertSessionHasNoErrors()->assertRedirect('/notes');
        $this->actingAs($charlie)->get('/notes')->assertInertia(fn (Assert $page) => $page->where('sent.0.to', [['name' => 'Sam', 'hearted' => false]]));

        expect(NoteRecipient::sole()->hidden_at)->not->toBeNull()
            ->and(OutboxMessage::where('kind', 'note')->count())->toBe(0);
        $this->actingAs($sam)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 0)->where('muted', [['id' => $charlie->id, 'name' => 'Charlie']]));
        $this->actingAs($sam)->patch('/notes/received/'.NoteRecipient::sole()->id.'/keep')->assertNotFound();

        // Unmuting doesn't bring old notes back.
        $this->actingAs($sam)->delete("/notes/mutes/{$charlie->id}");
        $this->actingAs($sam)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 0)->where('muted', []));
        noteFor($charlie, $sam);
        $this->actingAs($sam)->get('/notes')->assertInertia(fn (Assert $page) => $page->has('received', 1));
    });

    it('only mutes someone who could leave you a note', function () {
        $sam = scribbler('Sam');
        $this->actingAs($sam)->post('/notes/mutes', ['user_id' => scribbler('Stranger')->id])->assertNotFound();
        $this->actingAs($sam)->post('/notes/mutes', ['user_id' => $sam->id])->assertNotFound();
    });
});

describe('alerts switch', function () {
    it('turns alerts off and on, audited', function () {
        $sam = scribbler('Sam');

        $this->actingAs($sam)->patch('/notes/alerts', ['on' => false]);
        expect($sam->fresh()->note_alerts)->toBeFalse();
        $this->actingAs($sam)->patch('/notes/alerts', ['on' => true]);

        expect(AuditLog::whereIn('action', ['notes.alerts.disabled', 'notes.alerts.enabled'])->pluck('action')->all())->toBe(['notes.alerts.disabled', 'notes.alerts.enabled']);
    });
});

describe('retention', function () {
    it('purges dismissed and hidden copies after 30 days, then notes nobody has', function () {
        [$charlie, $sam, $alex] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex')];
        aboard('Home', $charlie, $sam, $alex);
        $sams = noteFor($charlie, $sam);
        $alexs = noteFor($charlie, $alex);
        $kept = noteFor($charlie, $sam, ['body' => 'Keep me']);

        $sams->update(['dismissed_at' => now()->subDays(31)]);
        $alexs->update(['hidden_at' => now()->subDays(29)]);
        $kept->update(['kept_at' => now()->subYear()]);

        expect(Retention::prune(now()->toImmutable()))->toBe(['copies' => 1, 'notes' => 1]);
        expect(NoteRecipient::pluck('id')->sort()->values()->all())->toBe([$alexs->id, $kept->id]);
    });

    it('goes with the sender’s account, and the recipient’s copy with theirs', function () {
        [$charlie, $sam, $alex] = [scribbler('Charlie'), scribbler('Sam'), scribbler('Alex')];
        aboard('Home', $charlie, $sam, $alex);
        noteFor($charlie, $sam);
        $toCharlie = noteFor($alex, $charlie);
        noteFor($sam, $charlie);

        $charlie->delete();

        expect(Note::where('sender_user_id', $charlie->id)->exists())->toBeFalse()
            ->and(NoteRecipient::where('recipient_user_id', $charlie->id)->exists())->toBeFalse()
            ->and(Note::find($toCharlie->note_id))->not->toBeNull();

        $this->actingAs($alex)->get('/notes')->assertInertia(fn (Assert $page) => $page->where('sent.0.to', []));
    });
});
