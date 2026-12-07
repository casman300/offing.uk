<?php

use App\Features\BirthdayEngine;
use App\Features\Calendar as CalendarFeature;
use App\Features\ConnectClaude;
use App\Features\Crews;
use App\Mcp\OffingServer;
use App\Mcp\Tools\DeleteEvent;
use App\Mcp\Tools\Find;
use App\Mcp\Tools\GetBriefing;
use App\Mcp\Tools\SaveEvent;
use App\Models\AiGrant;
use App\Models\AuditLog;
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

function scheduler(array $attributes = [], array $features = [ConnectClaude::class, CalendarFeature::class, Crews::class]): User
{
    $user = User::factory()->create($attributes + ['name' => 'Charlie', 'timezone' => 'Europe/London']);
    Feature::for($user)->activate($features);

    return $user;
}

function eventGrant(string $level = 'read', bool $private = false): void
{
    app()->instance(AiGrant::class, new AiGrant(['level' => $level, 'include_private' => $private, 'oauth_client_id' => null]));
}

/** An event on `$calendar`, made by `$by`, at London wall-clock times. */
function happening(Calendar $calendar, User $by, string $title, string $start, string $end, array $attributes = []): CalendarEvent
{
    $tz = $attributes['tzid'] ?? 'Europe/London';
    $allDay = $attributes['all_day'] ?? false;

    return $calendar->events()->create([
        'title' => $title,
        'starts_at' => CarbonImmutable::parse($start, $allDay ? 'UTC' : $tz)->utc(),
        'ends_at' => CarbonImmutable::parse($end, $allDay ? 'UTC' : $tz)->utc(),
        'tzid' => $tz,
        'created_by_user_id' => $by->id,
    ] + $attributes);
}

/** Home crew with `$user` as captain, `$mate` as crew, and a shared calendar. */
function sharedCalendar(User $user, string $editors = Calendar::EDITORS_CREW): array
{
    $mate = scheduler(['name' => 'Sam']);
    $crew = Crew::create(['name' => 'Home']);
    $crew->members()->create(['user_id' => $user->id, 'role' => CrewMember::CAPTAIN, 'joined_at' => now()]);
    $crew->members()->create(['user_id' => $mate->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);
    $calendar = Calendar::make(['name' => 'Home', 'colour' => Calendar::COLOURS[1], 'editors' => $editors]);
    $calendar->owner()->associate($crew)->save();

    return [$mate, $crew, $calendar];
}

describe('gating', function () {
    it('needs both connect-claude and the calendar flag', function () {
        eventGrant('edit');
        $user = scheduler(features: [ConnectClaude::class]);
        happening(Calendar::ensurePersonal($user), $user, 'Dentist', '2026-10-21 09:00', '2026-10-21 10:00');

        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee('Calendar events are not in Offing yet')
            ->assertDontSee('Dentist');
        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'dentist'])->assertDontSee('Dentist');
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00'])->assertNotRegistered();
        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => 1])->assertNotRegistered();

        $calendarOnly = scheduler(features: [CalendarFeature::class]);
        OffingServer::actingAs($calendarOnly)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00'])->assertNotRegistered();
        expect(CalendarEvent::where('title', 'X')->exists())->toBeFalse();
    });

    it('offers save_event from "add new" and delete_event only with "change"', function () {
        $user = scheduler();

        eventGrant('read');
        OffingServer::actingAs($user)->tools()->assertRegistered([GetBriefing::class, Find::class])->assertNotRegistered([SaveEvent::class, DeleteEvent::class]);

        eventGrant('write-new');
        OffingServer::actingAs($user)->tools()->assertRegistered(SaveEvent::class)->assertNotRegistered(DeleteEvent::class);

        eventGrant('edit');
        OffingServer::actingAs($user)->tools()->assertRegistered([SaveEvent::class, DeleteEvent::class]);
    });
});

describe('get_briefing', function () {
    it('lists calendars and the next 7 days of events, expanding repeats', function () {
        eventGrant();
        $user = scheduler();
        $mine = Calendar::ensurePersonal($user);
        [, , $home] = sharedCalendar($user, Calendar::EDITORS_CAPTAINS);
        $dentist = happening($mine, $user, 'Dentist', '2026-10-21 09:00', '2026-10-21 09:30', ['location' => 'High St']);
        $swim = happening($home, $user, 'Swim', '2026-10-01 18:00', '2026-10-01 19:00', ['rrule' => 'FREQ=WEEKLY']);
        happening($mine, $user, 'Too far', '2026-10-29 09:00', '2026-10-29 10:00');

        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertOk()
            ->assertSee([
                "- My calendar (calendar {$mine->id}): just you, you can add to it",
                "- Home (calendar {$home->id}): shared with Home, you can add to it",
                'Events today and the next 7 days (Tue 20 Oct – Tue 27 Oct):',
                "- Wed 21 Oct, 09:00–09:30: Dentist (event {$dentist->id}, My calendar) at High St",
                "- Thu 22 Oct, 18:00–19:00: Swim (event {$swim->id}, occurrence 2026-10-22T18:00:00, Home) — repeats",
                'Private events: hidden.',
            ])
            ->assertDontSee('Too far');
    });

    it('keeps a weekly event at the same local time across the clocks going back', function () {
        eventGrant();
        $user = scheduler();
        $cal = Calendar::ensurePersonal($user);
        // Every morning at 09:00 London: BST on the 24th, GMT from the 25th.
        happening($cal, $user, 'Parkrun', '2026-10-17 09:00', '2026-10-17 09:45', ['rrule' => 'FREQ=DAILY;COUNT=20']);

        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee(['Sat 24 Oct, 09:00–09:45: Parkrun', 'Sun 25 Oct, 09:00–09:45: Parkrun', 'Mon 26 Oct, 09:00–09:45: Parkrun']);
    });

    it('shows times in the user’s own timezone', function () {
        eventGrant();
        $user = scheduler(['timezone' => 'America/New_York']);
        happening(Calendar::ensurePersonal($user), $user, 'Call London', '2026-10-21 15:00', '2026-10-21 16:00');

        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee('Wed 21 Oct, 10:00–11:00: Call London');
    });
});

describe('the private-events switch', function () {
    it('hides the user’s own private events when off — busy blocks, and free ones not at all', function () {
        $user = scheduler();
        $cal = Calendar::ensurePersonal($user);
        happening($cal, $user, 'Pick up flowers', '2026-10-21 12:00', '2026-10-21 13:00', ['visibility' => CalendarEvent::PRIVATE, 'location' => 'Florist']);
        happening($cal, $user, 'Gift shopping', '2026-10-22 20:00', '2026-10-22 21:00', ['visibility' => CalendarEvent::PRIVATE, 'transparency' => CalendarEvent::FREE]);

        eventGrant('edit', private: false);
        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee(['Wed 21 Oct, 12:00–13:00: Busy — private, details hidden (My calendar)', 'Private events show only as "Busy"'])
            ->assertDontSee(['Pick up flowers', 'Florist', 'Gift shopping', 'Thu 22 Oct']);

        eventGrant('edit', private: true);
        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee(['Pick up flowers', 'at Florist — private', 'Gift shopping', 'shown as free', 'Private events: included.']);
    });

    it('never finds a private event by its hidden words, or by id', function () {
        $user = scheduler();
        $flowers = happening(Calendar::ensurePersonal($user), $user, 'Pick up flowers', '2026-10-21 12:00', '2026-10-21 13:00', ['visibility' => CalendarEvent::PRIVATE]);
        eventGrant('edit');

        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'flowers'])
            ->assertSee('Events matching “flowers”')->assertSee(': none.')->assertDontSee('Busy');
        OffingServer::actingAs($user)->tool(Find::class, ['event_id' => $flowers->id])
            ->assertSee("No event {$flowers->id} that this connection can see")->assertDontSee('flowers');
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $flowers->id, 'title' => 'Hacked'])->assertHasErrors(["No event {$flowers->id}"]);
        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $flowers->id])->assertHasErrors(["No event {$flowers->id}"]);

        expect($flowers->fresh()->title)->toBe('Pick up flowers')->and($flowers->fresh()->trashed())->toBeFalse();

        eventGrant('edit', private: true);
        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'flowers'])->assertSee("Pick up flowers (event {$flowers->id}");
    });

    it('never shows a crewmate’s private event, switch or not', function () {
        $user = scheduler();
        [$mate, , $home] = sharedCalendar($user);
        $theirs = happening($home, $mate, 'Surprise party plan', '2026-10-21 19:00', '2026-10-21 20:00', ['visibility' => CalendarEvent::PRIVATE]);
        eventGrant('edit', private: true);

        OffingServer::actingAs($user)->tool(GetBriefing::class)
            ->assertSee('Wed 21 Oct, 19:00–20:00: Busy — private, details hidden (Home)')
            ->assertDontSee('Surprise');
        OffingServer::actingAs($user)->tool(Find::class, ['event_id' => $theirs->id])->assertSee("No event {$theirs->id}");
    });
});

describe('find', function () {
    it('searches title, place and notes within a range, listing each date of a series', function () {
        eventGrant();
        $user = scheduler();
        $cal = Calendar::ensurePersonal($user);
        $yoga = happening($cal, $user, 'Yoga', '2026-10-06 07:00', '2026-10-06 08:00', ['rrule' => 'FREQ=WEEKLY', 'description' => 'bring a mat']);
        happening($cal, $user, 'Book club', '2026-10-28 19:00', '2026-10-28 21:00', ['location' => 'The Mat Factory']);
        happening($cal, $user, 'Dentist', '2026-10-28 09:00', '2026-10-28 10:00');

        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'mat', 'from' => '2026-10-20', 'to' => '2026-11-03'])
            ->assertOk()
            ->assertSee([
                'Events matching “mat”, Tue 20 Oct 2026 – Tue 3 Nov 2026:',
                "- Tue 20 Oct, 07:00–08:00: Yoga (event {$yoga->id}, occurrence 2026-10-20T07:00:00, My calendar) — repeats",
                "- Tue 27 Oct, 07:00–08:00: Yoga (event {$yoga->id}, occurrence 2026-10-27T07:00:00",
                "- Tue 3 Nov, 07:00–08:00: Yoga (event {$yoga->id}, occurrence 2026-11-03T07:00:00",
                'Book club',
            ])
            ->assertDontSee('Dentist');
    });

    it('filters by calendar and by crew, and refuses calendars you can’t see', function () {
        eventGrant();
        $user = scheduler();
        $mine = Calendar::ensurePersonal($user);
        [, $crew, $home] = sharedCalendar($user);
        happening($mine, $user, 'Mine only', '2026-10-22 09:00', '2026-10-22 10:00');
        happening($home, $user, 'Bins night', '2026-10-22 20:00', '2026-10-22 20:15');
        $stranger = scheduler(['name' => 'Stranger']);
        $theirs = Calendar::ensurePersonal($stranger);
        happening($theirs, $stranger, 'Not yours', '2026-10-22 09:00', '2026-10-22 10:00');

        OffingServer::actingAs($user)->tool(Find::class, ['calendar_id' => $home->id])
            ->assertSee(['Events on Home', 'Bins night'])->assertDontSee('Mine only');
        OffingServer::actingAs($user)->tool(Find::class, ['crew_id' => $crew->id])
            ->assertSee(["Events on Home's calendars", 'Bins night'])->assertDontSee('Mine only');
        OffingServer::actingAs($user)->tool(Find::class, ['calendar_id' => $theirs->id])
            ->assertHasErrors(["No calendar {$theirs->id}"]);
        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'yours'])->assertDontSee('Not yours');
    });

    it('finds events mentioning a person', function () {
        eventGrant();
        $user = scheduler(features: [ConnectClaude::class, CalendarFeature::class, BirthdayEngine::class]);
        $sue = $user->people()->create(['name' => 'Sue']);
        $cal = Calendar::ensurePersonal($user);
        happening($cal, $user, 'Lunch with Sue', '2026-11-02 12:00', '2026-11-02 13:00');
        happening($cal, $user, 'Lunch alone', '2026-11-03 12:00', '2026-11-03 13:00');

        OffingServer::actingAs($user)->tool(Find::class, ['person_id' => $sue->id])
            ->assertSee(["Sue (person {$sue->id})", 'Events mentioning “Sue”', 'Mon 2 Nov, 12:00–13:00: Lunch with Sue'])
            ->assertDontSee('Lunch alone');
    });

    it('shows one event in full, with its next dates and their occurrence keys', function () {
        eventGrant();
        $user = scheduler();
        $swim = happening(Calendar::ensurePersonal($user), $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', [
            'rrule' => 'FREQ=WEEKLY', 'location' => 'Lido', 'description' => 'Goggles!', 'exdates' => ['2026-10-25T07:30:00'],
        ]);

        OffingServer::actingAs($user)->tool(Find::class, ['event_id' => $swim->id])
            ->assertSee([
                "Swim (event {$swim->id})",
                'First date: Sun 4 Oct, 07:30–08:30.',
                'Repeats: Every week.',
                // The 25th is skipped; the clocks change but 07:30 stays 07:30.
                '- Sun 1 Nov, 07:30–08:30 (occurrence 2026-11-01T07:30:00)',
                'Skipped dates: 2026-10-25T07:30:00.',
                'Where: Lido.',
                'Notes: Goggles!',
                'Private: no. Shown as: busy.',
            ])
            ->assertDontSee('Sun 25 Oct, 07:30');
    });
});

describe('save_event', function () {
    it('adds a timed event to the user’s own calendar, audited without content', function () {
        eventGrant('write-new');
        $user = scheduler();

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'Dentist', 'start' => '2026-10-28T09:00', 'location' => 'High St', 'notes' => 'Bring forms'])
            ->assertOk()
            ->assertSee(['Added: “Dentist”', 'on My calendar: Wed 28 Oct, 09:00–10:00.']);

        $event = CalendarEvent::sole();
        expect($event->starts_at->toIso8601String())->toBe('2026-10-28T09:00:00+00:00')
            ->and($event->tzid)->toBe('Europe/London')
            ->and($event->created_by_user_id)->toBe($user->id)
            ->and($event->description)->toBe('Bring forms');

        $audit = AuditLog::where('action', 'event.created')->sole();
        expect($audit->subject_id)->toBe($event->id)
            ->and($audit->meta)->toMatchArray(['via' => 'ai', 'recurring' => false, 'private' => false])
            ->and(json_encode($audit->meta))->not->toContain('Dentist')->not->toContain('High St')->not->toContain('forms');
    });

    it('converts across the clocks changing: a BST time and a GMT time are both what the user said', function () {
        eventGrant('write-new');
        $user = scheduler();

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'Before', 'start' => '2026-10-24T09:00'])->assertOk();
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'After', 'start' => '2026-10-26T09:00'])->assertOk();

        expect(CalendarEvent::where('title', 'Before')->sole()->starts_at->format('H:i'))->toBe('08:00')
            ->and(CalendarEvent::where('title', 'After')->sole()->starts_at->format('H:i'))->toBe('09:00');
    });

    it('adds all-day and repeating events, built by Repeat and expanded by sabre', function () {
        eventGrant('write-new');
        $user = scheduler();

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'Half term', 'start' => '2026-10-26', 'end' => '2026-10-30'])
            ->assertSee('Mon 26 Oct – Fri 30 Oct, all day');
        OffingServer::actingAs($user)->tool(SaveEvent::class, [
            'title' => 'Football', 'start' => '2026-10-21T18:00', 'end' => '2026-10-21T19:30',
            'repeat' => 'weekly', 'repeat_days' => ['WE', 'FR'], 'repeat_count' => 6,
        ])->assertSee('repeating: Every week on Wed, Fri, 6 times.');

        expect(CalendarEvent::where('title', 'Football')->sole()->rrule)->toBe('FREQ=WEEKLY;BYDAY=WE,FR;COUNT=6')
            ->and(CalendarEvent::where('title', 'Half term')->sole()->ends_at->toDateString())->toBe('2026-10-31');

        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'football', 'from' => '2026-10-20', 'to' => '2026-12-31'])
            ->assertSee(['Wed 21 Oct, 18:00–19:30', 'Fri 23 Oct', 'Wed 28 Oct', 'Fri 30 Oct', 'Wed 4 Nov', 'Fri 6 Nov'])
            ->assertDontSee('Wed 11 Nov');
    });

    it('treats a quick repeat of the same new event as a retry', function () {
        eventGrant('write-new');
        $user = scheduler();
        $args = ['title' => 'Dentist', 'start' => '2026-10-28T09:00'];

        OffingServer::actingAs($user)->tool(SaveEvent::class, $args)->assertSee('Added');
        OffingServer::actingAs($user)->tool(SaveEvent::class, $args)->assertSee('Already added a moment ago');
        expect(CalendarEvent::count())->toBe(1);

        $this->travel(5)->minutes();
        OffingServer::actingAs($user)->tool(SaveEvent::class, $args)->assertSee('Added');
        expect(CalendarEvent::count())->toBe(2);
    });

    it('checks the calendar: one you can add to, never someone else’s', function () {
        eventGrant('write-new');
        $user = scheduler();
        [$mate, , $home] = sharedCalendar(scheduler(['name' => 'Captain']), Calendar::EDITORS_CAPTAINS);
        $home->owner->members()->create(['user_id' => $user->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);
        $stranger = Calendar::ensurePersonal(scheduler());

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00', 'calendar_id' => $home->id])
            ->assertHasErrors(["Calendar {$home->id} isn't one the user can add to"]);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00', 'calendar_id' => $stranger->id])
            ->assertHasErrors(["Calendar {$stranger->id} isn't one the user can add to"]);
        expect(CalendarEvent::count())->toBe(0);
    });

    it('validates like the app’s form', function () {
        eventGrant('write-new');
        $user = scheduler();

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['start' => '2026-10-28T09:00'])->assertHasErrors(['title is needed']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '28/10/2026'])->assertHasErrors(['YYYY-MM-DDTHH:MM']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00', 'end' => '2026-10-28T08:00'])->assertHasErrors(['end after it starts']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28', 'end' => '2026-10-28T10:00'])->assertHasErrors(['all day, so end is a date']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'X', 'start' => '2026-10-28T09:00', 'timezone' => 'Mars/Olympus'])->assertHasErrors();
        expect(CalendarEvent::count())->toBe(0);
    });

    it('needs “change” access to update, and says so', function () {
        eventGrant('write-new');
        $user = scheduler();
        $event = happening(Calendar::ensurePersonal($user), $user, 'Dentist', '2026-10-28 09:00', '2026-10-28 10:00');

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $event->id, 'title' => 'Doctor'])
            ->assertHasErrors(['Read, add and change']);
        expect($event->fresh()->title)->toBe('Dentist');
    });

    it('updates only what’s passed, keeping the length when the start moves', function () {
        eventGrant('edit');
        $user = scheduler();
        $event = happening(Calendar::ensurePersonal($user), $user, 'Dentist', '2026-10-28 09:00', '2026-10-28 09:30', ['location' => 'High St', 'description' => 'forms']);

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $event->id, 'start' => '2026-10-29T14:00', 'location' => null])
            ->assertOk()
            ->assertSee(['Updated (location, start, end)', 'Thu 29 Oct, 14:00–14:30']);

        $event->refresh();
        expect($event->title)->toBe('Dentist')->and($event->location)->toBeNull()->and($event->description)->toBe('forms')
            ->and($event->sequence)->toBe(1);

        $audit = AuditLog::where('action', 'event.updated')->sole();
        expect($audit->meta['fields'])->toBe(['location', 'start', 'end'])
            ->and(json_encode($audit->meta))->not->toContain('High St');

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $event->id, 'title' => 'Dentist'])->assertSee('Nothing to change');
        expect($event->fresh()->sequence)->toBe(1);
    });

    it('changes one date of a series on its own, keyed in local time across the clock change', function () {
        eventGrant('edit');
        $user = scheduler();
        $swim = happening(Calendar::ensurePersonal($user), $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY']);

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'start' => '2026-11-01T09:00', 'title' => 'Late swim'])
            ->assertOk()
            ->assertSee(['Changed just that date', '“Late swim”', 'Sun 1 Nov, 09:00–10:00']);

        $override = CalendarEvent::where('series_id', $swim->id)->sole();
        expect($override->recurrence_id)->toBe('2026-11-01T07:30:00')
            ->and($override->rrule)->toBeNull()
            ->and($override->starts_at->toIso8601String())->toBe('2026-11-01T09:00:00+00:00')
            ->and($swim->fresh()->title)->toBe('Swim')
            ->and(AuditLog::where('action', 'event.occurrence_updated')->sole()->meta)->toMatchArray(['series_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'fields' => ['title', 'start']]);

        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'swim', 'from' => '2026-10-25', 'to' => '2026-11-08'])
            ->assertSee([
                'Sun 25 Oct, 07:30–08:30: Swim',
                "Sun 1 Nov, 09:00–10:00: Late swim (event {$override->id}, My calendar) — one date of a series",
                'Sun 8 Nov, 07:30–08:30: Swim',
            ])
            ->assertDontSee('Sun 1 Nov, 07:30');

        // The same date again edits that override rather than making another.
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'location' => 'Lido'])->assertOk();
        expect(CalendarEvent::where('series_id', $swim->id)->sole()->location)->toBe('Lido');

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-02T07:30:00', 'title' => 'X'])
            ->assertHasErrors(['has no date 2026-11-02T07:30:00']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-08T07:30:00', 'repeat' => 'daily'])
            ->assertHasErrors(['can\'t repeat']);
    });

    it('warns when changing a series’ pattern resets its edited dates', function () {
        eventGrant('edit');
        $user = scheduler();
        $swim = happening(Calendar::ensurePersonal($user), $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY', 'exdates' => ['2026-10-25T07:30:00']]);

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'repeat_every' => 2])
            ->assertSee(['Updated (repeat)', 'Every 2 weeks', 'were reset']);
        expect($swim->fresh()->rrule)->toBe('FREQ=WEEKLY;INTERVAL=2')->and($swim->fresh()->exdates)->toBeNull();
    });

    it('can’t change events on a captains-only calendar as crew', function () {
        eventGrant('edit');
        $user = scheduler();
        $captain = scheduler(['name' => 'Captain']);
        [, $crew, $home] = sharedCalendar($captain, Calendar::EDITORS_CAPTAINS);
        $crew->members()->create(['user_id' => $user->id, 'role' => CrewMember::CREW, 'joined_at' => now()]);
        $event = happening($home, $captain, 'Campaign night', '2026-10-28 19:00', '2026-10-28 22:00');

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $event->id, 'title' => 'Mine now'])->assertHasErrors(['only its captains can']);
        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $event->id])->assertHasErrors(['only its captains can']);
        expect($event->fresh()->title)->toBe('Campaign night');
    });

    it('notes when a new private event will be hidden from this connection', function () {
        eventGrant('write-new');
        $user = scheduler();

        OffingServer::actingAs($user)->tool(SaveEvent::class, ['title' => 'Flowers', 'start' => '2026-10-28T12:00', 'private' => true])
            ->assertSee('only see it as busy');
        expect(CalendarEvent::sole()->isPrivate())->toBeTrue();
    });
});

describe('delete_event', function () {
    it('deletes a whole event softly, and undoes it', function () {
        eventGrant('edit');
        $user = scheduler();
        $event = happening(Calendar::ensurePersonal($user), $user, 'Dentist', '2026-10-28 09:00', '2026-10-28 10:00');

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $event->id])->assertSee("Deleted “Dentist” (event {$event->id})");
        expect($event->fresh()->trashed())->toBeTrue();
        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $event->id])->assertSee('was already deleted');

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $event->id, 'undo' => true])->assertSee('Put back “Dentist”');
        expect($event->fresh()->trashed())->toBeFalse()
            ->and(AuditLog::whereIn('action', ['event.deleted', 'event.restored'])->pluck('action')->all())->toBe(['event.deleted', 'event.restored'])
            ->and(json_encode(AuditLog::where('action', 'event.deleted')->sole()->meta))->not->toContain('Dentist');
    });

    it('removes one date of a series, and puts it back', function () {
        eventGrant('edit');
        $user = scheduler();
        $swim = happening(Calendar::ensurePersonal($user), $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY']);

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00'])
            ->assertSee('Removed just that date (2026-11-01T07:30:00)');
        expect($swim->fresh()->exdates)->toBe(['2026-11-01T07:30:00'])->and($swim->fresh()->trashed())->toBeFalse();

        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'swim', 'from' => '2026-10-25', 'to' => '2026-11-08'])
            ->assertSee(['Sun 25 Oct', 'Sun 8 Nov'])->assertDontSee('Sun 1 Nov');

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'undo' => true])
            ->assertSee('Put back that date');
        expect($swim->fresh()->exdates)->toBeNull()
            ->and(AuditLog::where('action', 'event.occurrence_deleted')->sole()->meta)->toMatchArray(['occurrence' => '2026-11-01T07:30:00', 'via' => 'ai']);
    });

    it('removes an edited date with its edit, and undo brings both back', function () {
        eventGrant('edit');
        $user = scheduler();
        $swim = happening(Calendar::ensurePersonal($user), $user, 'Swim', '2026-10-04 07:30', '2026-10-04 08:30', ['rrule' => 'FREQ=WEEKLY']);
        OffingServer::actingAs($user)->tool(SaveEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'title' => 'Late swim'])->assertOk();

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00'])->assertSee('Removed just that date');
        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'swim', 'from' => '2026-11-01', 'to' => '2026-11-01'])->assertSee(': none.');

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $swim->id, 'occurrence' => '2026-11-01T07:30:00', 'undo' => true])->assertOk();
        OffingServer::actingAs($user)->tool(Find::class, ['text' => 'swim', 'from' => '2026-11-01', 'to' => '2026-11-01'])->assertSee('Late swim');
    });

    it('isn’t there without “change” access', function () {
        eventGrant('write-new');
        $user = scheduler();
        $event = happening(Calendar::ensurePersonal($user), $user, 'Dentist', '2026-10-28 09:00', '2026-10-28 10:00');

        OffingServer::actingAs($user)->tool(DeleteEvent::class, ['event_id' => $event->id])->assertNotRegistered();
        expect($event->fresh()->trashed())->toBeFalse();
    });
});
