<?php

use App\Features\Calendar as CalendarFeature;
use App\Features\Crews;
use App\Features\Sharing;
use App\Models\Calendar;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Event as CalendarEvent;
use App\Models\FeedSubscription;
use App\Models\Person;
use App\Models\Share;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/*
 * What each share level sees of the grantor's events (spec §7). `private`
 * and busy/free are independent flags; tagging only matters to Tagged only.
 */

beforeEach(function () {
    // Thursday 26 November 2026, GMT.
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00', 'Europe/London'));
});

function sharer(string $name): User
{
    $user = User::factory()->create(['name' => $name, 'timezone' => 'Europe/London']);
    Feature::for($user)->activate([CalendarFeature::class, Crews::class, Sharing::class]);

    return $user;
}

/** An accepted share, as if offered and accepted through the pages. */
function shareCalendar(User $grantor, User $grantee, string $level, string $status = Share::ACCEPTED): Share
{
    $share = new Share(['grantee_email' => mb_strtolower($grantee->email), 'level' => $level]);
    $share->grantor()->associate($grantor);
    $share->grantee()->associate($grantee);
    $share->status = $status;
    $share->accepted_at = $status === Share::ACCEPTED ? now() : null;
    $share->save();

    return $share;
}

/** One of $owner's People, linked to $account (as accepting a share with it does). */
function personFor(User $owner, ?User $account, string $name): Person
{
    $person = Person::factory()->create(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'name' => $name]);
    $person->forceFill(['linked_user_id' => $account?->id])->save();

    return $person;
}

/** @param  list<Person>  $tags */
function sharedEvent(Calendar $calendar, User $by, string $title, bool $private = false, bool $free = false, array $tags = []): CalendarEvent
{
    $event = new CalendarEvent([
        'title' => $title,
        'location' => 'Somewhere',
        'starts_at' => CarbonImmutable::parse('2026-11-30 09:00', 'Europe/London')->utc(),
        'ends_at' => CarbonImmutable::parse('2026-11-30 10:00', 'Europe/London')->utc(),
        'tzid' => 'Europe/London',
        'visibility' => $private ? CalendarEvent::PRIVATE : CalendarEvent::NORMAL,
        'transparency' => $free ? CalendarEvent::FREE : CalendarEvent::BUSY,
        'created_by_user_id' => $by->id,
    ]);
    $event->calendar()->associate($calendar)->save();
    $event->tags()->sync(array_map(fn (Person $p) => $p->id, $tags));

    return $event;
}

/** @return list<array<string, mixed>> */
function sharedOccurrences(User $user): array
{
    return test()->actingAs($user)->getJson('/calendar/occurrences?start=2026-11-30T00:00:00&end=2026-12-07T00:00:00')->assertOk()->json();
}

/*
 * The matrix: level × private × free × tagged-for-the-grantee → what the
 * grantee sees: 'details', 'busy' (a detail-free block) or 'hidden'.
 */
$matrix = [];
foreach ([Share::PARTNER, Share::FULL_READ, Share::TAGGED_ONLY] as $level) {
    foreach ([false, true] as $private) {
        foreach ([false, true] as $free) {
            foreach ([false, true] as $tagged) {
                $expected = match (true) {
                    $private => $level === Share::PARTNER && ! $free ? 'busy' : 'hidden',
                    $level === Share::TAGGED_ONLY => $tagged ? 'details' : 'hidden',
                    default => 'details',
                };
                $name = sprintf('%s, %s, %s, %s → %s', $level, $private ? 'private' : 'normal', $free ? 'free' : 'busy', $tagged ? 'tagged' : 'untagged', $expected);
                $matrix[$name] = [$level, $private, $free, $tagged, $expected];
            }
        }
    }
}

it('shows each level exactly what §7 says', function (string $level, bool $private, bool $free, bool $tagged, string $expected) {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $calendar = Calendar::ensurePersonal($charlie);
    $samInPeople = personFor($charlie, $sam, 'Sam B');
    $event = sharedEvent($calendar, $charlie, 'Pick up flowers', $private, $free, $tagged ? [$samInPeople] : []);
    shareCalendar($charlie, $sam, $level);

    $items = sharedOccurrences($sam);
    $page = $this->actingAs($sam)->get("/calendar/events/{$event->id}");

    if ($expected === 'hidden') {
        expect($items)->toBe([]);
        $page->assertNotFound();

        return;
    }

    expect($items)->toHaveCount(1);
    $item = $items[0];
    expect($item['calendar_id'])->toBe($calendar->id)
        ->and($item['can_edit'])->toBeFalse();

    if ($expected === 'busy') {
        expect($item['title'])->toBe('Busy')
            ->and($item['busy_block'])->toBeTrue()
            ->and($item['event_id'])->toBeNull()
            ->and($item['location'])->toBeNull()
            ->and($item['tags'])->toBe([]);
        $page->assertNotFound();

        return;
    }

    expect($item['title'])->toBe('Pick up flowers')
        ->and($item['busy_block'])->toBeFalse()
        ->and($item['event_id'])->toBe($event->id)
        ->and($item['free'])->toBe($free)
        ->and($item['tags'])->toBe($tagged ? ['Sam B'] : []);
    $page->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('calendar/event')
        ->where('event.title', 'Pick up flowers')
        ->where('event.can_edit', false)
        ->where('event.shared_by.name', 'Charlie')
        ->where('event.shared_by.level', Share::levelLabel($level)));
})->with($matrix);

it('shows nothing until an offer is accepted, and nothing once it ends', function (string $status) {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $event = sharedEvent(Calendar::ensurePersonal($charlie), $charlie, 'Dentist');
    shareCalendar($charlie, $sam, Share::PARTNER, $status);

    expect(sharedOccurrences($sam))->toBe([]);
    $this->actingAs($sam)->get("/calendar/events/{$event->id}")->assertNotFound();
    $this->actingAs($sam)->get('/calendar')->assertInertia(fn (Assert $p) => $p->has('calendars', 1));
})->with([Share::OFFERED, Share::DECLINED, Share::REVOKED, Share::LEFT, Share::REPLACED]);

it('is one-way: the grantee shares nothing back', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    shareCalendar($charlie, $sam, Share::PARTNER);
    $samsEvent = sharedEvent(Calendar::ensurePersonal($sam), $sam, 'Sam’s thing');

    expect(sharedOccurrences($charlie))->toBe([]);
    $this->actingAs($charlie)->get("/calendar/events/{$samsEvent->id}")->assertNotFound();
});

it('lists shared calendars after your own, toggleable and read-only', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    Calendar::ensurePersonal($charlie);
    $work = Calendar::make(['name' => 'Work', 'colour' => Calendar::COLOURS[2]]);
    $work->owner()->associate($charlie)->save();
    shareCalendar($charlie, $sam, Share::FULL_READ);

    $this->actingAs($sam)->get('/calendar')->assertInertia(fn (Assert $p) => $p
        ->has('calendars', 3)
        ->where('calendars.0.name', 'My calendar')
        ->where('calendars.0.shared_by', null)
        ->where('calendars.0.can_edit', true)
        ->where('calendars.1.name', 'My calendar')
        ->where('calendars.1.shared_by', ['name' => 'Charlie', 'level' => 'Full read'])
        ->where('calendars.1.can_edit', false)
        ->where('calendars.2.name', 'Work')
        ->where('calendars.2.shared_by.name', 'Charlie')
        ->where('sharing', true));
});

it('never shares the grantor’s crew calendars or subscriptions', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    Calendar::ensurePersonal($charlie);
    $crew = Crew::create(['name' => 'D&D']);
    $crew->members()->create(['user_id' => $charlie->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $crewCalendar = Calendar::make(['name' => 'Campaign', 'colour' => Calendar::COLOURS[3]]);
    $crewCalendar->owner()->associate($crew)->save();
    sharedEvent($crewCalendar, $charlie, 'Session zero');

    $subscription = (new FeedSubscription)->forceFill(['user_id' => $charlie->id, 'url' => 'https://example.com/a.ics', 'host' => 'example.com', 'name' => 'Footy', 'colour' => Calendar::COLOURS[4]]);
    $subscription->save();
    $feed = Calendar::make(['name' => 'Footy', 'colour' => Calendar::COLOURS[4]]);
    $feed->owner()->associate($charlie);
    $feed->feed_subscription_id = $subscription->id;
    $feed->save();
    sharedEvent($feed, $charlie, 'Match');

    shareCalendar($charlie, $sam, Share::PARTNER);

    expect(sharedOccurrences($sam))->toBe([]);
    $this->actingAs($sam)->get('/calendar')->assertInertia(fn (Assert $p) => $p->has('calendars', 2)->where('calendars.1.shared_by.name', 'Charlie'));
});

it('counts only tags of a person linked to the grantee', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $alex = sharer('Alex');
    $calendar = Calendar::ensurePersonal($charlie);
    sharedEvent($calendar, $charlie, 'With Alex', tags: [personFor($charlie, $alex, 'Alex')]);
    sharedEvent($calendar, $charlie, 'With an unlinked Sam', tags: [personFor($charlie, null, 'Sam (unlinked)')]);
    shareCalendar($charlie, $sam, Share::TAGGED_ONLY);

    expect(sharedOccurrences($sam))->toBe([]);
});

it('counts a tagged crew passenger who has an account', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $crew = Crew::create(['name' => 'Home']);
    $crew->members()->create(['user_id' => $charlie->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $samAboard = Person::factory()->create(['owner_type' => (new Crew)->getMorphClass(), 'owner_id' => $crew->id, 'name' => 'Sam']);
    $samAboard->forceFill(['linked_user_id' => $sam->id])->save();
    sharedEvent(Calendar::ensurePersonal($charlie), $charlie, 'Cinema', tags: [$samAboard]);
    shareCalendar($charlie, $sam, Share::TAGGED_ONLY);

    expect(collect(sharedOccurrences($sam))->pluck('title')->all())->toBe(['Cinema']);
});

it('applies the level to each date of a series, edited dates included', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $samInPeople = personFor($charlie, $sam, 'Sam');
    $series = sharedEvent(Calendar::ensurePersonal($charlie), $charlie, 'Swim', tags: [$samInPeople]);
    $series->forceFill(['rrule' => 'FREQ=DAILY;COUNT=3'])->save();
    shareCalendar($charlie, $sam, Share::TAGGED_ONLY);

    // Moving one date keeps its tags, so it still shows.
    $this->actingAs($charlie)->post("/calendar/events/{$series->id}/move", [
        'start' => '2026-12-01T18:00:00', 'end' => '2026-12-01T19:00:00', 'all_day' => false, 'occurrence' => '2026-12-01T09:00:00', 'scope' => 'one',
    ])->assertRedirect();

    $items = collect(sharedOccurrences($sam));
    expect($items)->toHaveCount(3)
        ->and($items->pluck('start')->all())->toBe(['2026-11-30T09:00:00', '2026-12-01T18:00:00', '2026-12-02T09:00:00']);
});

it('hides everything shared once the grantee’s flag is off', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $event = sharedEvent(Calendar::ensurePersonal($charlie), $charlie, 'Dentist');
    shareCalendar($charlie, $sam, Share::PARTNER);
    Feature::for($sam)->deactivate(Sharing::class);

    expect(sharedOccurrences($sam))->toBe([]);
    $this->actingAs($sam)->get("/calendar/events/{$event->id}")->assertNotFound();
});

it('is read-only whatever the level', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    $calendar = Calendar::ensurePersonal($charlie);
    $event = sharedEvent($calendar, $charlie, 'Dentist');
    shareCalendar($charlie, $sam, Share::PARTNER);

    $this->actingAs($sam)->get("/calendar/events/{$event->id}/edit")->assertForbidden();
    $this->actingAs($sam)->delete("/calendar/events/{$event->id}")->assertForbidden();
    $this->actingAs($sam)->post("/calendar/events/{$event->id}/move", ['start' => '2026-12-01T09:00:00', 'end' => '2026-12-01T10:00:00', 'all_day' => false])->assertForbidden();
    $this->actingAs($sam)->patch("/calendar/calendars/{$calendar->id}", ['name' => 'Mine now'])->assertForbidden();
    $this->actingAs($sam)->post('/calendar/events', [
        'calendar_id' => $calendar->id, 'title' => 'Sneaky', 'start_date' => '2026-12-01', 'start_time' => '09:00', 'end_date' => '2026-12-01',
        'end_time' => '10:00', 'tzid' => 'Europe/London', 'repeat' => ['freq' => 'none'],
    ])->assertSessionHasErrors('calendar_id');

    expect($event->fresh()->title)->toBe('Dentist')
        ->and($calendar->fresh()->name)->toBe('My calendar')
        ->and(CalendarEvent::query()->where('title', 'Sneaky')->exists())->toBeFalse();

    // And the form never offers someone else's calendar.
    $this->actingAs($sam)->get('/calendar/events/create')->assertInertia(fn (Assert $p) => $p
        ->has('calendars', 1)
        ->where('calendars.0.id', Calendar::ensurePersonal($sam)->id));
});

it('keeps shared calendars out of the grantee’s own outbound feed', function () {
    $charlie = sharer('Charlie');
    $sam = sharer('Sam');
    sharedEvent(Calendar::ensurePersonal($charlie), $charlie, 'Charlie’s dentist');
    shareCalendar($charlie, $sam, Share::PARTNER);

    expect(Calendar::query()->visibleTo($sam)->pluck('owner_id')->all())->not->toContain($charlie->id)
        ->and(Calendar::query()->visibleTo($sam, withShared: true)->pluck('owner_id')->all())->toContain($charlie->id);
});
