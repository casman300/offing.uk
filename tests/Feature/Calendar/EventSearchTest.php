<?php

use App\Features\Calendar as CalendarFeature;
use App\Features\Crews;
use App\Models\Calendar;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Event as CalendarEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Pennant\Feature;

beforeEach(function () {
    // Tuesday 20 October 2026, BST. The clocks go back on Sunday 25th.
    $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00', 'Europe/London'));
});

function searcher(array $attributes = []): User
{
    $user = User::factory()->create($attributes + ['timezone' => 'Europe/London']);
    Feature::for($user)->activate([CalendarFeature::class, Crews::class]);

    return $user;
}

function searchable(Calendar $calendar, User $by, string $title, string $start, string $end, array $attributes = []): CalendarEvent
{
    // forceFill: an override's series_id and recurrence_id aren't fillable.
    return tap($calendar->events()->make()->forceFill([
        'title' => $title,
        'starts_at' => CarbonImmutable::parse($start, 'Europe/London')->utc(),
        'ends_at' => CarbonImmutable::parse($end, 'Europe/London')->utc(),
        'tzid' => 'Europe/London',
        'created_by_user_id' => $by->id,
    ] + $attributes))->save();
}

it('is behind the calendar flag', function () {
    $this->actingAs(User::factory()->create())->getJson('/calendar/search?q=x')->assertNotFound();
});

it('finds words in the title, place or notes, newest last', function () {
    $user = searcher();
    $cal = Calendar::ensurePersonal($user);
    searchable($cal, $user, 'Book club', '2026-11-04 19:00', '2026-11-04 21:00');
    searchable($cal, $user, 'Dinner', '2026-10-30 19:00', '2026-10-30 21:00', ['location' => 'The Book Shop café']);
    searchable($cal, $user, 'Lunch', '2026-10-22 12:00', '2026-10-22 13:00', ['description' => 'return library BOOK']);
    searchable($cal, $user, 'Dentist', '2026-10-23 09:00', '2026-10-23 10:00');

    $response = $this->actingAs($user)->getJson('/calendar/search?q=book')->assertOk();

    expect(collect($response->json('items'))->pluck('title')->all())->toBe(['Lunch', 'Dinner', 'Book club'])
        ->and($response->json('items.0.calendar'))->toBe('My calendar')
        ->and($response->json('items.0.start'))->toBe('2026-10-22T12:00:00')
        ->and($response->json('more'))->toBe(0)
        ->and($response->json('from'))->toBe('2025-10-20')
        ->and($response->json('to'))->toBe('2027-10-20');
});

it('treats % and _ as plain characters', function () {
    $user = searcher();
    $cal = Calendar::ensurePersonal($user);
    searchable($cal, $user, '100% fun', '2026-10-22 12:00', '2026-10-22 13:00');
    searchable($cal, $user, 'Ordinary', '2026-10-22 14:00', '2026-10-22 15:00');

    expect(collect($this->actingAs($user)->getJson('/calendar/search?q=%25')->json('items'))->pluck('title')->all())->toBe(['100% fun']);
});

it('lists each matching date of a repeating event in the range, at the same local time across the clocks changing', function () {
    $user = searcher();
    $cal = Calendar::ensurePersonal($user);
    $swim = searchable($cal, $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY', 'exdates' => ['2026-11-01T07:30:00']]);

    $items = collect($this->actingAs($user)->getJson('/calendar/search?q=swim&from=2026-10-18&to=2026-11-08')->assertOk()->json('items'));

    expect($items->pluck('start')->all())->toBe(['2026-10-18T07:30:00', '2026-10-25T07:30:00', '2026-11-08T07:30:00'])
        ->and($items->pluck('occurrence')->all())->toBe(['2026-10-18T07:30:00', '2026-10-25T07:30:00', '2026-11-08T07:30:00'])
        ->and($items->every(fn ($i) => $i['event_id'] === $swim->id && $i['recurring']))->toBeTrue();
});

it('finds a date edited on its own by its own words, and leaves the series out that day', function () {
    $user = searcher();
    $cal = Calendar::ensurePersonal($user);
    $swim = searchable($cal, $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY']);
    $gala = searchable($cal, $user, 'Swim gala', '2026-10-25 14:00', '2026-10-25 17:00', ['series_id' => $swim->id, 'recurrence_id' => '2026-10-25T07:30:00']);

    $items = collect($this->actingAs($user)->getJson('/calendar/search?q=swim&from=2026-10-25&to=2026-10-25')->json('items'));
    expect($items->pluck('title')->all())->toBe(['Swim gala'])->and($items[0]['event_id'])->toBe($gala->id);

    $items = collect($this->actingAs($user)->getJson('/calendar/search?q=gala')->json('items'));
    expect($items->pluck('title')->all())->toBe(['Swim gala']);
});

it('searches shared crew calendars, but never finds someone else’s private event by its words', function () {
    $me = searcher();
    $sam = searcher(['name' => 'Sam']);
    $crew = Crew::create(['name' => 'Home']);
    $crew->members()->create(['user_id' => $me->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $crew->members()->create(['user_id' => $sam->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);
    $home = Calendar::make(['name' => 'Home', 'colour' => Calendar::COLOURS[1]]);
    $home->owner()->associate($crew)->save();
    searchable($home, $sam, 'Plumber visit', '2026-10-22 09:00', '2026-10-22 10:00');
    searchable($home, $sam, 'Plan surprise for Charlie', '2026-10-23 20:00', '2026-10-23 21:00', ['visibility' => CalendarEvent::PRIVATE]);
    $mine = searchable(Calendar::ensurePersonal($me), $me, 'My own surprise', '2026-10-24 20:00', '2026-10-24 21:00', ['visibility' => CalendarEvent::PRIVATE]);
    $stranger = searcher();
    searchable(Calendar::ensurePersonal($stranger), $stranger, 'Stranger plumber', '2026-10-22 09:00', '2026-10-22 10:00');

    $this->actingAs($me);
    expect(collect($this->getJson('/calendar/search?q=plumber')->json('items'))->pluck('title')->all())->toBe(['Plumber visit'])
        // My own private event: I see what it is. Sam's: never found.
        ->and(collect($this->getJson('/calendar/search?q=surprise')->json('items'))->pluck('event_id')->all())->toBe([$mine->id]);

    // With no words, the range lists everything — Sam's private one only as Busy.
    $items = collect($this->getJson('/calendar/search?from=2026-10-23&to=2026-10-23')->json('items'));
    expect($items->pluck('title')->all())->toBe(['Busy'])->and($items[0]['event_id'])->toBeNull();
});

it('needs words or dates, a sensible range, and caps the list', function () {
    $user = searcher();
    $cal = Calendar::ensurePersonal($user);
    searchable($cal, $user, 'Daily stand-up', '2026-01-01 09:00', '2026-01-01 09:15', ['rrule' => 'FREQ=DAILY']);
    $this->actingAs($user);

    $this->getJson('/calendar/search')->assertStatus(422);
    $this->getJson('/calendar/search?q=x&from=2026-01-01&to=2028-06-01')->assertStatus(422)->assertJsonValidationErrors('to');
    $this->getJson('/calendar/search?q=x&from=2026-02-01&to=2026-01-01')->assertStatus(422)->assertJsonValidationErrors('to');

    $response = $this->getJson('/calendar/search?q=stand-up&from=2026-10-20&to=2027-10-20')->assertOk();
    expect($response->json('items'))->toHaveCount(100)->and($response->json('more'))->toBe(366 - 100);
});
