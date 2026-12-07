<?php

use App\Features\Calendar as CalendarFeature;
use App\Features\Crews;
use App\Features\Features;
use App\Features\Sharing;
use App\Mail\ShareOfferedMail;
use App\Models\AuditLog;
use App\Models\Calendar;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Event as CalendarEvent;
use App\Models\Person;
use App\Models\Share;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/*
 * Share consent (spec §7, §22): offered, in force only once accepted;
 * declined, left or revoked; every step audited.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00', 'Europe/London'));
    Mail::fake();
});

function offerer(string $name, ?string $email = null): User
{
    $user = User::factory()->create(['name' => $name, 'timezone' => 'Europe/London'] + ($email ? ['email' => $email] : []));
    Feature::for($user)->activate([CalendarFeature::class, Crews::class, Sharing::class]);

    return $user;
}

function offerTo(User $from, string $email, string $level = Share::FULL_READ, array $extra = []): Share
{
    test()->actingAs($from)->post('/calendar/sharing', ['email' => $email, 'level' => $level] + $extra)->assertSessionHasNoErrors();

    return Share::query()->where('grantor_user_id', $from->id)->latest('id')->firstOrFail();
}

function dentistFor(User $owner): CalendarEvent
{
    $event = new CalendarEvent([
        'title' => 'Dentist',
        'starts_at' => CarbonImmutable::parse('2026-11-30 09:00', 'Europe/London')->utc(),
        'ends_at' => CarbonImmutable::parse('2026-11-30 10:00', 'Europe/London')->utc(),
        'tzid' => 'Europe/London',
        'created_by_user_id' => $owner->id,
    ]);
    $event->calendar()->associate(Calendar::ensurePersonal($owner))->save();

    return $event;
}

/** @return list<string> */
function titlesSeenBy(User $user): array
{
    return collect(test()->actingAs($user)->getJson('/calendar/occurrences?start=2026-11-30T00:00:00&end=2026-12-07T00:00:00')->assertOk()->json())->pluck('title')->all();
}

describe('access', function () {
    it('is behind the sharing and calendar flags', function () {
        $calendarOnly = User::factory()->create();
        Feature::for($calendarOnly)->activate(CalendarFeature::class);
        $sharingOnly = User::factory()->create();
        Feature::for($sharingOnly)->activate(Sharing::class);

        $this->actingAs($calendarOnly)->get('/calendar/sharing')->assertNotFound();
        $this->actingAs($sharingOnly)->get('/calendar/sharing')->assertNotFound();
        $this->actingAs(offerer('Charlie'))->get('/calendar/sharing')->assertOk()->assertInertia(fn (Assert $p) => $p->component('calendar/sharing'));
    });

    it('is a flag that starts with admins', function () {
        expect((new Sharing)->stage->name)->toBe('Admins')
            ->and(collect(Features::classes()))->toContain(Sharing::class);
    });
});

describe('offering', function () {
    it('offers to an account, emails them, and audits it — nothing shared yet', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        dentistFor($charlie);

        $this->actingAs($charlie)->post('/calendar/sharing', ['email' => 'Sam@Example.com ', 'level' => Share::PARTNER])
            ->assertSessionHas('status', 'Offered to sam@example.com. Nothing is shared until they accept.');

        $share = Share::query()->sole();
        expect($share->status)->toBe(Share::OFFERED)
            ->and($share->grantee_user_id)->toBe($sam->id)
            ->and($share->grantee_email)->toBe('sam@example.com')
            ->and($share->level)->toBe(Share::PARTNER)
            ->and(titlesSeenBy($sam))->toBe([]);

        Mail::assertQueued(ShareOfferedMail::class, fn (ShareOfferedMail $mail) => $mail->hasTo('sam@example.com') && $mail->offeredBy === 'Charlie' && $mail->level === 'Partner');
        expect(AuditLog::query()->where('action', 'share.offered')->where('subject_id', $share->id)->where('actor_id', $charlie->id)->exists())->toBeTrue();
    });

    it('says the same for an address with no account, emails nobody, and waits for one', function () {
        $charlie = offerer('Charlie');
        dentistFor($charlie);

        $this->actingAs($charlie)->post('/calendar/sharing', ['email' => 'new@example.com', 'level' => Share::FULL_READ])
            ->assertSessionHas('status', 'Offered to new@example.com. Nothing is shared until they accept.');
        Mail::assertNothingQueued();

        // They join later: the offer is waiting for them.
        $newcomer = offerer('Nell', 'new@example.com');
        $share = Share::query()->sole();
        expect($share->grantee_user_id)->toBeNull();

        $this->actingAs($newcomer)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p
            ->has('received', 1)
            ->where('received.0.from', 'Charlie')
            ->where('received.0.status', Share::OFFERED));

        $this->actingAs($newcomer)->post("/calendar/sharing/{$share->id}/accept")->assertSessionHasNoErrors();
        expect($share->fresh()->grantee_user_id)->toBe($newcomer->id)
            ->and(titlesSeenBy($newcomer))->toBe(['Dentist']);
    });

    it('shows the owner the address, not the account’s name, until they accept', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam Smith', 'sam@example.com');
        $share = offerTo($charlie, 'sam@example.com');

        $this->actingAs($charlie)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p
            ->where('given.0.to', 'sam@example.com')
            ->where('given.0.status', Share::OFFERED));

        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept");

        $this->actingAs($charlie)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p
            ->where('given.0.to', 'Sam Smith')
            ->where('given.0.status', Share::ACCEPTED));
    });

    it('won’t share with yourself', function () {
        $charlie = offerer('Charlie', 'charlie@example.com');

        $this->actingAs($charlie)->post('/calendar/sharing', ['email' => 'CHARLIE@example.com', 'level' => Share::PARTNER])->assertSessionHasErrors('email');
        expect(Share::query()->count())->toBe(0);
    });

    it('won’t offer twice to the same person while one is live, but will after it ends', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $first = offerTo($charlie, 'sam@example.com');

        $this->actingAs($charlie)->post('/calendar/sharing', ['email' => 'sam@example.com', 'level' => Share::PARTNER])->assertSessionHasErrors('email');

        $this->actingAs($sam)->post("/calendar/sharing/{$first->id}/decline");
        offerTo($charlie, 'sam@example.com', Share::PARTNER);
        expect(Share::query()->count())->toBe(2);
    });

    it('validates the level', function () {
        $this->actingAs(offerer('Charlie'))->post('/calendar/sharing', ['email' => 'sam@example.com', 'level' => 'editor'])->assertSessionHasErrors('level');
    });

    it('offers crewmates as quick picks, and only crewmates', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam');
        $stranger = offerer('Stranger');
        $crew = Crew::create(['name' => 'Home']);
        $crew->members()->create(['user_id' => $charlie->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
        $crew->members()->create(['user_id' => $sam->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);

        $this->actingAs($charlie)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p
            ->has('crewmates', 1)
            ->where('crewmates.0', ['id' => $sam->id, 'name' => 'Sam']));

        $this->actingAs($charlie)->post('/calendar/sharing', ['user_id' => $stranger->id, 'level' => Share::PARTNER])->assertSessionHasErrors('email');
        $this->actingAs($charlie)->post('/calendar/sharing', ['user_id' => $sam->id, 'level' => Share::PARTNER])->assertSessionHasNoErrors();

        expect(Share::query()->sole()->grantee_user_id)->toBe($sam->id);
        // Already offered: no longer a quick pick.
        $this->actingAs($charlie)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p->has('crewmates', 0));
    });

    it('only takes one of your own People to link', function () {
        $charlie = offerer('Charlie');
        $someoneElses = Person::factory()->create();

        $this->actingAs($charlie)->post('/calendar/sharing', ['email' => 'sam@example.com', 'level' => Share::TAGGED_ONLY, 'person_id' => $someoneElses->id])
            ->assertSessionHasErrors('person_id');
    });

    it('renders the offer email', function () {
        $html = (new ShareOfferedMail('Charlie', 'Partner', 'https://offing.test/calendar/sharing'))->render();

        expect($html)->toContain('Charlie would like to share their calendar')
            ->toContain('Partner')
            ->toContain('https://offing.test/calendar/sharing');
    });
});

describe('answering', function () {
    it('accepts: the share is in force, the person is linked, and it’s audited', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $samInPeople = Person::factory()->create(['owner_type' => $charlie->getMorphClass(), 'owner_id' => $charlie->id, 'name' => 'Sam']);
        dentistFor($charlie);
        $share = offerTo($charlie, 'sam@example.com', Share::FULL_READ, ['person_id' => $samInPeople->id]);

        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept")
            ->assertSessionHas('status', 'You can now see Charlie’s calendar (Full read).');

        $share->refresh();
        expect($share->status)->toBe(Share::ACCEPTED)
            ->and($share->accepted_at)->not->toBeNull()
            ->and($samInPeople->fresh()->linked_user_id)->toBe($sam->id)
            ->and(titlesSeenBy($sam))->toBe(['Dentist']);

        $audit = AuditLog::query()->where('action', 'share.accepted')->sole();
        expect($audit->actor_id)->toBe($sam->id)
            ->and($audit->subject_id)->toBe($share->id)
            ->and($audit->meta['linked_person_id'])->toBe($samInPeople->id);
    });

    it('answers once', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $share = offerTo($charlie, 'sam@example.com');

        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept")->assertRedirect();
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept")->assertNotFound();
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/decline")->assertNotFound();
        expect(AuditLog::query()->where('action', 'share.accepted')->count())->toBe(1);
    });

    it('can only be answered by the person it was offered to', function () {
        $charlie = offerer('Charlie');
        offerer('Sam', 'sam@example.com');
        $eve = offerer('Eve');
        $share = offerTo($charlie, 'sam@example.com');

        $this->actingAs($eve)->post("/calendar/sharing/{$share->id}/accept")->assertNotFound();
        $this->actingAs($eve)->post("/calendar/sharing/{$share->id}/decline")->assertNotFound();
        $this->actingAs($charlie)->post("/calendar/sharing/{$share->id}/accept")->assertNotFound();
        expect($share->fresh()->status)->toBe(Share::OFFERED);
    });

    it('declines: nothing shared, the person isn’t linked, and it’s audited', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $samInPeople = Person::factory()->create(['owner_type' => $charlie->getMorphClass(), 'owner_id' => $charlie->id]);
        dentistFor($charlie);
        $share = offerTo($charlie, 'sam@example.com', Share::PARTNER, ['person_id' => $samInPeople->id]);

        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/decline")->assertSessionHas('status', 'Declined. Nothing was shared.');

        expect($share->fresh()->status)->toBe(Share::DECLINED)
            ->and($share->fresh()->ended_at)->not->toBeNull()
            ->and($samInPeople->fresh()->linked_user_id)->toBeNull()
            ->and(titlesSeenBy($sam))->toBe([])
            ->and(AuditLog::query()->where('action', 'share.declined')->where('actor_id', $sam->id)->where('subject_id', $share->id)->exists())->toBeTrue();

        // Gone from the owner's list.
        $this->actingAs($charlie)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p->has('given', 0));
    });

    it('lets the recipient leave, audited', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        dentistFor($charlie);
        $share = offerTo($charlie, 'sam@example.com');
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept");

        $this->actingAs($charlie)->post("/calendar/sharing/{$share->id}/leave")->assertNotFound();
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/leave")->assertSessionHas('status', 'You no longer see Charlie’s calendar.');

        expect($share->fresh()->status)->toBe(Share::LEFT)
            ->and(titlesSeenBy($sam))->toBe([])
            ->and(AuditLog::query()->where('action', 'share.left')->where('actor_id', $sam->id)->exists())->toBeTrue();
    });

    it('replaces an older share from the same owner when a newer one is accepted', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $old = offerTo($charlie, 'sam@example.com');
        $this->actingAs($sam)->post("/calendar/sharing/{$old->id}/accept");
        // An offer to an old address that's since become this account's.
        $newer = new Share(['grantee_email' => 'old-sam@example.com', 'level' => Share::PARTNER]);
        $newer->grantor()->associate($charlie);
        $newer->grantee()->associate($sam);
        $newer->status = Share::OFFERED;
        $newer->save();

        $this->actingAs($sam)->post("/calendar/sharing/{$newer->id}/accept");

        expect($old->fresh()->status)->toBe(Share::REPLACED)
            ->and($newer->fresh()->status)->toBe(Share::ACCEPTED)
            ->and(Share::receivedBy($sam)->sole()->id)->toBe($newer->id)
            ->and(AuditLog::query()->where('action', 'share.replaced')->where('subject_id', $old->id)->exists())->toBeTrue();
    });
});

describe('revoking', function () {
    it('lets the owner stop a share, audited', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        dentistFor($charlie);
        $share = offerTo($charlie, 'sam@example.com');
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept");
        expect(titlesSeenBy($sam))->toBe(['Dentist']);

        $this->actingAs($sam)->delete("/calendar/sharing/{$share->id}")->assertNotFound();
        $this->actingAs($charlie)->delete("/calendar/sharing/{$share->id}")->assertSessionHas('status', 'Stopped sharing. They no longer see your calendar.');

        expect($share->fresh()->status)->toBe(Share::REVOKED)
            ->and(titlesSeenBy($sam))->toBe([])
            ->and(AuditLog::query()->where('action', 'share.revoked')->where('actor_id', $charlie->id)->where('subject_id', $share->id)->first()?->meta)->toMatchArray(['was' => Share::ACCEPTED]);
    });

    it('lets the owner withdraw an offer before it’s answered', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        $share = offerTo($charlie, 'sam@example.com');

        $this->actingAs($charlie)->delete("/calendar/sharing/{$share->id}")->assertSessionHas('status', 'Withdrew the offer.');

        expect($share->fresh()->status)->toBe(Share::REVOKED);
        $this->actingAs($sam)->post("/calendar/sharing/{$share->id}/accept")->assertNotFound();
        $this->actingAs($sam)->get('/calendar/sharing')->assertInertia(fn (Assert $p) => $p->has('received', 0));
    });

    it('goes with either account', function () {
        $charlie = offerer('Charlie');
        $sam = offerer('Sam', 'sam@example.com');
        offerTo($charlie, 'sam@example.com');

        $sam->delete();
        expect(Share::query()->count())->toBe(0);
    });
});
