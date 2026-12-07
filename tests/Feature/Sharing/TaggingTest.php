<?php

use App\Features\Calendar as CalendarFeature;
use App\Features\Crews;
use App\Features\Sharing;
use App\Models\Calendar;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Event as CalendarEvent;
use App\Models\Person;
use App\Models\Share;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;

/* Tagging people on events (spec §6 event_tags, §7). */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00', 'Europe/London'));
});

function tagger(string $name = 'Charlie', bool $sharing = true): User
{
    $user = User::factory()->create(['name' => $name, 'timezone' => 'Europe/London']);
    Feature::for($user)->activate([CalendarFeature::class, Crews::class]);
    if ($sharing) {
        Feature::for($user)->activate(Sharing::class);
    }

    return $user;
}

function ownPerson(User $owner, string $name): Person
{
    return Person::factory()->create(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id, 'name' => $name]);
}

function taggedPayload(Calendar $calendar, array $tags, array $overrides = []): array
{
    return array_replace([
        'calendar_id' => $calendar->id,
        'title' => 'Dinner',
        'all_day' => false,
        'start_date' => '2026-11-30',
        'start_time' => '19:00',
        'end_date' => '2026-11-30',
        'end_time' => '21:00',
        'tzid' => 'Europe/London',
        'location' => '',
        'description' => '',
        'private' => false,
        'free' => false,
        'repeat' => ['freq' => 'none', 'interval' => 1, 'days' => [], 'ends' => 'never', 'count' => null, 'until' => null],
        'tags' => $tags,
    ], $overrides);
}

/** Home crew with Charlie aboard, a passenger, and a crew calendar. */
function homeCrew(User $captain): array
{
    $crew = Crew::create(['name' => 'Home']);
    $crew->members()->create(['user_id' => $captain->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $alfie = Person::factory()->create(['owner_type' => (new Crew)->getMorphClass(), 'owner_id' => $crew->id, 'name' => 'Alfie']);
    $calendar = Calendar::make(['name' => 'Home', 'colour' => Calendar::COLOURS[1]]);
    $calendar->owner()->associate($crew)->save();

    return [$crew, $alfie, $calendar];
}

it('tags your own people, and shows them on the event and in the views', function () {
    $charlie = tagger();
    $sam = ownPerson($charlie, 'Sam');
    $alex = ownPerson($charlie, 'Alex');
    $calendar = Calendar::ensurePersonal($charlie);

    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($calendar, [$sam->id, $alex->id]))->assertSessionHasNoErrors();

    $event = CalendarEvent::query()->sole();
    expect($event->tags()->pluck('name')->sort()->values()->all())->toBe(['Alex', 'Sam']);

    $this->actingAs($charlie)->get("/calendar/events/{$event->id}")->assertInertia(fn (Assert $p) => $p
        ->where('event.tags', [['name' => 'Alex', 'is_you' => false], ['name' => 'Sam', 'is_you' => false]]));

    $items = $this->actingAs($charlie)->getJson('/calendar/occurrences?start=2026-11-30T00:00:00&end=2026-12-01T00:00:00')->json();
    expect($items[0]['tags'])->toBe(['Alex', 'Sam']);
});

it('won’t tag someone else’s People', function () {
    $charlie = tagger();
    $theirs = ownPerson(tagger('Eve'), 'Eve’s friend');

    $this->actingAs($charlie)->post('/calendar/events', taggedPayload(Calendar::ensurePersonal($charlie), [$theirs->id]))->assertSessionHasErrors('tags');
    expect(CalendarEvent::query()->count())->toBe(0);
});

it('tags crew people on your own calendar, but only the crew’s own people on a crew calendar', function () {
    $charlie = tagger();
    [, $alfie, $crewCalendar] = homeCrew($charlie);
    $sam = ownPerson($charlie, 'Sam');

    // Your calendar: your People and your crews' people.
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload(Calendar::ensurePersonal($charlie), [$sam->id, $alfie->id]))->assertSessionHasNoErrors();

    // A crew calendar: tagging a private person would show their name to the whole crew.
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($crewCalendar, [$sam->id], ['title' => 'Crew thing']))->assertSessionHasErrors('tags');
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($crewCalendar, [$alfie->id], ['title' => 'Crew thing']))->assertSessionHasNoErrors();

    expect(CalendarEvent::query()->where('title', 'Crew thing')->sole()->tags()->pluck('name')->all())->toBe(['Alfie']);
});

it('offers the form who can be tagged on which calendar', function () {
    $charlie = tagger();
    [, $alfie, $crewCalendar] = homeCrew($charlie);
    $sam = ownPerson($charlie, 'Sam');
    $mine = Calendar::ensurePersonal($charlie);

    $this->actingAs($charlie)->get('/calendar/events/create')->assertInertia(fn (Assert $p) => $p
        ->where('tagging', true)
        ->where('people', [
            ['id' => $alfie->id, 'name' => 'Alfie', 'group' => 'Home'],
            ['id' => $sam->id, 'name' => 'Sam', 'group' => 'Your people'],
        ])
        ->where("taggable.{$mine->id}", fn ($ids) => collect($ids)->sort()->values()->all() === collect([$sam->id, $alfie->id])->sort()->values()->all())
        ->where("taggable.{$crewCalendar->id}", [$alfie->id]));
});

it('replaces the tags on edit', function () {
    $charlie = tagger();
    $sam = ownPerson($charlie, 'Sam');
    $alex = ownPerson($charlie, 'Alex');
    $calendar = Calendar::ensurePersonal($charlie);
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($calendar, [$sam->id]));
    $event = CalendarEvent::query()->sole();

    $this->actingAs($charlie)->get("/calendar/events/{$event->id}/edit")->assertInertia(fn (Assert $p) => $p->where('values.tags', [$sam->id]));
    $this->actingAs($charlie)->put("/calendar/events/{$event->id}", taggedPayload($calendar, [$alex->id]))->assertSessionHasNoErrors();

    expect($event->tags()->pluck('name')->all())->toBe(['Alex']);
});

it('leaves tags alone without the flag', function () {
    $charlie = tagger(sharing: false);
    $sam = ownPerson($charlie, 'Sam');
    $calendar = Calendar::ensurePersonal($charlie);
    $event = new CalendarEvent(['title' => 'Dinner', 'starts_at' => now(), 'ends_at' => now()->addHour(), 'tzid' => 'Europe/London', 'created_by_user_id' => $charlie->id]);
    $event->calendar()->associate($calendar)->save();
    $event->tags()->attach($sam);

    $this->actingAs($charlie)->get("/calendar/events/{$event->id}/edit")->assertInertia(fn (Assert $p) => $p->where('tagging', false)->where('people', []));
    $this->actingAs($charlie)->put("/calendar/events/{$event->id}", taggedPayload($calendar, []))->assertSessionHasNoErrors();

    expect($event->tags()->pluck('name')->all())->toBe(['Sam']);
});

it('starts an edited date with the series’ tags, and lets it differ', function () {
    $charlie = tagger();
    $sam = ownPerson($charlie, 'Sam');
    $alex = ownPerson($charlie, 'Alex');
    $calendar = Calendar::ensurePersonal($charlie);
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($calendar, [$sam->id], ['repeat' => ['freq' => 'daily', 'interval' => 1, 'days' => [], 'ends' => 'count', 'count' => 3, 'until' => null]]));
    $series = CalendarEvent::query()->sole();

    $this->actingAs($charlie)->get("/calendar/events/{$series->id}/one/edit?at=2026-12-01T19:00:00")->assertInertia(fn (Assert $p) => $p->where('values.tags', [$sam->id]));

    $this->actingAs($charlie)->post("/calendar/events/{$series->id}/one?at=2026-12-01T19:00:00", taggedPayload($calendar, [$alex->id], ['start_date' => '2026-12-01', 'end_date' => '2026-12-01']))->assertSessionHasNoErrors();

    $override = CalendarEvent::query()->whereNotNull('series_id')->sole();
    expect($override->tags()->pluck('name')->all())->toBe(['Alex'])
        ->and($series->tags()->pluck('name')->all())->toBe(['Sam']);
});

it('drops a deleted person from the tags', function () {
    $charlie = tagger();
    $sam = ownPerson($charlie, 'Sam');
    $calendar = Calendar::ensurePersonal($charlie);
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload($calendar, [$sam->id]));
    $event = CalendarEvent::query()->sole();

    $sam->delete();

    expect($event->tags()->count())->toBe(0);
    $this->actingAs($charlie)->get("/calendar/events/{$event->id}")->assertInertia(fn (Assert $p) => $p->where('event.tags', []));
});

it('marks you on an event you’re tagged in', function () {
    $charlie = tagger();
    $sam = tagger('Sam');
    $samInPeople = ownPerson($charlie, 'Sam');
    $samInPeople->forceFill(['linked_user_id' => $sam->id])->save();
    $this->actingAs($charlie)->post('/calendar/events', taggedPayload(Calendar::ensurePersonal($charlie), [$samInPeople->id]));
    $event = CalendarEvent::query()->sole();

    // Charlie's own view of it: Sam isn't "you" to Charlie.
    $this->actingAs($charlie)->get("/calendar/events/{$event->id}")->assertInertia(fn (Assert $p) => $p->where('event.tags.0.is_you', false));

    // Sam, through a Tagged only share, is.
    $share = new Share(['grantee_email' => $sam->email, 'level' => Share::TAGGED_ONLY]);
    $share->grantor()->associate($charlie);
    $share->grantee()->associate($sam);
    $share->status = Share::ACCEPTED;
    $share->save();
    $this->actingAs($sam)->get("/calendar/events/{$event->id}")->assertInertia(fn (Assert $p) => $p->where('event.tags.0', ['name' => 'Sam', 'is_you' => true]));
});
