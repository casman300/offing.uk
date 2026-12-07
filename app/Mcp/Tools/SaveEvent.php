<?php

namespace App\Mcp\Tools;

use App\Mcp\Text;
use App\Mcp\Tools\Concerns\ReadsCalendar;
use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use App\Support\Calendar\Agenda;
use App\Support\Calendar\EventWriter;
use App\Support\Calendar\Occurrence;
use App\Support\Calendar\Occurrences;
use App\Support\Calendar\Repeat;
use App\Support\ConnectClaude\AccessLevel;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Add an event, or change one (spec §12) — the whole series, or with
 * `occurrence` just one date of it (an override, like "just this one" in
 * the app). Adding needs "Read and add new"; changing needs "Read, add and
 * change". Same validation and saving as the app's form (EventWriter); the
 * repeat pattern is built from simple fields, never a raw RRULE.
 *
 * With "include my private events" off, the connection can't see into the
 * user's private events, so it can't change them either: they read as not
 * found. Audited with field names only, never titles or notes.
 */
#[Name('save_event')]
#[Title('Save event')]
#[Description(<<<'TEXT'
    Add an event to one of the user's calendars, or update one by event_id. Times are wall-clock in `timezone` (default: the user's). start "YYYY-MM-DDTHH:MM" is a timed event; start "YYYY-MM-DD" is all-day (end is then the last day, inclusive). end defaults to an hour after start (or the same day); on update, moving start keeps the length.
    To change just one date of a repeating event, give event_id plus that date's occurrence key (from find). On update, only the fields you pass change; pass null to clear location or notes. calendar_id defaults to the user's own calendar when adding.
    Repeats: repeat daily|weekly|monthly|yearly|none, with optional repeat_every, repeat_days (weekly: MO..SU), and repeat_count or repeat_until to end it.
    Check get_briefing or find first so you don't add something twice. The result gives the event id, so a mistake can be put right straight away.
    TEXT)]
#[IsDestructive]
class SaveEvent extends Tool
{
    use ReadsCalendar;

    /** A repeat of the same new event this soon is a retry, not a second event. */
    public const DUPLICATE_SECONDS = 120;

    /** What a changed column is called in the result and the audit log. */
    private const FIELD_NAMES = [
        'title' => 'title',
        'description' => 'notes',
        'location' => 'location',
        'starts_at' => 'start',
        'ends_at' => 'end',
        'tzid' => 'timezone',
        'all_day' => 'all day',
        'rrule' => 'repeat',
        'visibility' => 'private',
        'transparency' => 'free/busy',
        'calendar_id' => 'calendar',
    ];

    private const REPEAT_INPUTS = ['repeat', 'repeat_every', 'repeat_days', 'repeat_count', 'repeat_until'];

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->calendarOn($user) && $this->allows(AccessLevel::WriteNew);
    }

    public function handle(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $input = $request->validate([
            'event_id' => ['nullable', 'integer'],
            'occurrence' => ['nullable', 'string', 'max:20'],
            'calendar_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:200'],
            'start' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/'],
            'end' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/'],
            'timezone' => ['nullable', 'timezone:all'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'private' => ['nullable', 'boolean'],
            'free' => ['nullable', 'boolean'],
            'repeat' => ['nullable', Rule::in(['none', ...array_keys(Repeat::FREQS)])],
            'repeat_every' => ['nullable', 'integer', 'between:1,99'],
            'repeat_days' => ['nullable', 'array'],
            'repeat_days.*' => [Rule::in(Repeat::DAYS)],
            'repeat_count' => ['nullable', 'integer', 'between:1,999'],
            'repeat_until' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'start.regex' => 'start is YYYY-MM-DDTHH:MM for a timed event, or YYYY-MM-DD for all day.',
            'end.regex' => 'end is YYYY-MM-DDTHH:MM for a timed event, or YYYY-MM-DD for all day.',
        ]);

        if (isset($input['occurrence']) && ! isset($input['event_id'])) {
            return Response::error('occurrence needs the event_id of the repeating event it belongs to.');
        }

        if (isset($input['repeat_count'], $input['repeat_until'])) {
            return Response::error('Give repeat_count or repeat_until, not both.');
        }

        // Only what was actually passed: a null clears a field on update.
        $given = array_intersect_key($request->all(), $input);

        return isset($input['event_id'])
            ? $this->update($user, (int) $input['event_id'], $given)
            : $this->create($user, $given);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->description('Leave out to add an event; give it to update that event, e.g. 12 from "(event 12)".'),
            'occurrence' => $schema->string()->description('With event_id of a repeating event: change just this date, e.g. "2026-10-25T09:00:00" from "(event 12, occurrence 2026-10-25T09:00:00)".'),
            'calendar_id' => $schema->integer()->description('Which calendar, e.g. 3 from "(calendar 3)". Defaults to the user\'s own calendar when adding.'),
            'title' => $schema->string()->max(200)->description('Required when adding.'),
            'start' => $schema->string()->description('YYYY-MM-DDTHH:MM (timed) or YYYY-MM-DD (all day), in `timezone`. Required when adding.'),
            'end' => $schema->string()->description('Same format as start. Timed: the end time. All day: the last day, inclusive.'),
            'timezone' => $schema->string()->description('IANA zone the times are in, e.g. "Europe/London". Defaults to the user\'s timezone (or the event\'s, on update).'),
            'location' => $schema->string()->max(255)->nullable(),
            'notes' => $schema->string()->max(5000)->nullable(),
            'private' => $schema->boolean()->description('Only the user sees what it is; anyone else on the calendar sees "Busy".'),
            'free' => $schema->boolean()->description('Shown as free rather than busy (e.g. a reminder that doesn\'t block time).'),
            'repeat' => $schema->string()->enum(['none', ...array_keys(Repeat::FREQS)])->description('How it repeats; "none" stops a series repeating.'),
            'repeat_every' => $schema->integer()->min(1)->max(99)->description('Every N days/weeks/months/years. Default 1.'),
            'repeat_days' => $schema->array()->items($schema->string()->enum(Repeat::DAYS))->description('Weekly only: which days, e.g. ["MO","TH"]. The start\'s own day is always included.'),
            'repeat_count' => $schema->integer()->min(1)->max(999)->description('End after this many times.'),
            'repeat_until' => $schema->string()->description('End on this date, YYYY-MM-DD, inclusive.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     */
    private function create(User $user, array $given): Response
    {
        foreach (['title', 'start'] as $required) {
            if (blank($given[$required] ?? null)) {
                return Response::error("{$required} is needed to add an event.");
            }
        }

        if (isset($given['calendar_id'])) {
            $calendar = Agenda::visibleCalendars($user)->firstWhere('id', (int) $given['calendar_id']);

            if ($calendar === null || ! $calendar->editableBy($user)) {
                return Response::error("Calendar {$given['calendar_id']} isn't one the user can add to — check the calendars in get_briefing.");
            }
        } else {
            $calendar = Agenda::visibleCalendars($user)->first(fn (Calendar $c) => ! $c->isCrewCalendar()) ?? Calendar::ensurePersonal($user);
        }

        $tz = $user->timezone ?? User::DEFAULT_TIMEZONE;
        $base = [
            'calendar_id' => $calendar->id,
            'title' => '',
            'all_day' => false,
            'start_date' => null,
            'start_time' => null,
            'end_date' => null,
            'end_time' => null,
            'tzid' => $tz,
            'location' => '',
            'description' => '',
            'private' => false,
            'free' => false,
            'repeat' => Repeat::fields(null, $tz, false),
        ];

        $data = $this->apply($base, $given, isNew: true);

        if (is_string($data)) {
            return Response::error($data);
        }

        $valid = $this->validated($data);
        $twin = $this->recentTwin($user, $valid);

        if ($twin !== null) {
            return Response::text("Already added a moment ago — not added twice. {$this->summary($twin, $user)}");
        }

        $event = new Event(['created_by_user_id' => $user->id]);
        EventWriter::save($event, $valid, $user);
        $event->refresh();

        $this->audit($user, 'event.created', $event, [
            'calendar_id' => $event->calendar_id,
            'recurring' => $event->isRecurring(),
            'all_day' => $event->all_day,
            'private' => $event->isPrivate(),
        ]);

        return Response::text("Added: {$this->summary($event, $user)}".$this->privateNote($event));
    }

    /**
     * @param  array<string, mixed>  $given
     */
    private function update(User $user, int $id, array $given): Response
    {
        if (! $this->allows(AccessLevel::Edit)) {
            return $this->notAllowed(AccessLevel::Edit, 'change events already on the calendar');
        }

        $event = $this->visibleEvent($user, $id);

        if ($event === null) {
            return Response::error("No event {$id} that this connection can see — check the ids in get_briefing or find.");
        }

        if (! $event->calendar->editableBy($user)) {
            return Response::error("The user can't change events on {$event->calendar->name}: only its captains can.");
        }

        $key = $given['occurrence'] ?? null;
        unset($given['event_id'], $given['occurrence']);

        if (isset($given['calendar_id']) && (int) $given['calendar_id'] !== $event->calendar_id) {
            $calendar = Agenda::visibleCalendars($user)->firstWhere('id', (int) $given['calendar_id']);

            if ($event->isOverride() || $key !== null) {
                return Response::error('One date of a series stays on the series\' calendar. Move the whole event instead (leave out occurrence).');
            }

            if ($calendar === null || ! $calendar->editableBy($user)) {
                return Response::error("Calendar {$given['calendar_id']} isn't one the user can add to — check the calendars in get_briefing.");
            }
        }

        if ($key !== null) {
            return $this->updateOne($user, $event, $key, $given);
        }

        $data = $this->apply(EventWriter::values($event, $event->starts_at, $event->ends_at), $given, isNew: false, single: $event->isOverride());

        if (is_string($data)) {
            return Response::error($data);
        }

        $hadEdits = ! empty($event->exdates) || $event->overrides()->exists();
        $patternChanged = EventWriter::save($event, $this->validated($data), $user);
        $changed = $this->changedFields($event);

        if ($changed === []) {
            return Response::text("Nothing to change. {$this->summary($event, $user)}");
        }

        $this->audit($user, 'event.updated', $event, ['fields' => $changed]);

        $reset = $patternChanged && $hadEdits && $event->isRecurring()
            ? ' Its skipped and separately edited dates belonged to the old pattern, so they were reset.'
            : '';

        return Response::text('Updated ('.implode(', ', $changed)."): {$this->summary($event, $user)}{$reset}".$this->privateNote($event));
    }

    /**
     * One date of a series, on its own. A date already edited on its own is
     * that override's event; otherwise this makes the override.
     *
     * @param  array<string, mixed>  $given
     */
    private function updateOne(User $user, Event $series, string $key, array $given): Response
    {
        if (! $series->isRecurring()) {
            return Response::error("Event {$series->id} doesn't repeat — leave out occurrence to change it.");
        }

        if (array_intersect(array_keys($given), self::REPEAT_INPUTS) !== []) {
            return Response::error('One date of a series can\'t repeat. To change the pattern, leave out occurrence.');
        }

        $existing = $series->overrides()->where('recurrence_id', $key)->first();

        if ($existing !== null) {
            if (! $existing->detailsVisibleTo($user, $this->includePrivate())) {
                return Response::error("No date {$key} in event {$series->id} that this connection can see.");
            }

            return $this->update($user, $existing->id, $given);
        }

        $occurrence = Occurrences::find($series, $key);

        if ($occurrence === null) {
            return Response::error("Event {$series->id} has no date {$key} — use find with event_id to see its dates and their occurrence keys.");
        }

        $override = EventWriter::newOverride($series, $key, $user);
        $base = [...EventWriter::values($series, $occurrence->start, $occurrence->end), 'repeat' => Repeat::fields(null, $series->tzid, $series->all_day)];
        $data = $this->apply($base, $given, isNew: false, single: true);

        if (is_string($data)) {
            return Response::error($data);
        }

        EventWriter::save($override, $this->validated($data), $user);
        $override->refresh();

        $this->audit($user, 'event.occurrence_updated', $override, [
            'series_id' => $series->id,
            'occurrence' => $key,
            'fields' => array_values(array_intersect(['title', 'notes', 'location', 'start', 'end', 'timezone', 'private', 'free'], array_keys($given))),
        ]);

        return Response::text("Changed just that date of event {$series->id}; it's now its own event. {$this->summary($override, $user)}".$this->privateNote($override));
    }

    /**
     * The tool's inputs, laid over the form's fields.
     *
     * @param  array<string, mixed>  $base  EventWriter::values() shape
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>|string the form data, or why it can't be
     */
    private function apply(array $base, array $given, bool $isNew, bool $single = false): array|string
    {
        $data = $base;

        foreach (['title' => 'title', 'location' => 'location', 'notes' => 'description', 'private' => 'private', 'free' => 'free'] as $in => $field) {
            if (array_key_exists($in, $given)) {
                $data[$field] = $given[$in] ?? ($field === 'private' || $field === 'free' ? false : '');
            }
        }

        if (isset($given['calendar_id'])) {
            $data['calendar_id'] = (int) $given['calendar_id'];
        }

        if (isset($given['timezone'])) {
            $data['tzid'] = $given['timezone'];
        }

        // Where it was, as instants, so moving the start keeps the length.
        $was = $isNew ? null : $this->span($base);

        if (isset($given['start'])) {
            $allDay = strlen($given['start']) === 10;
            [$data['start_date'], $data['start_time']] = $this->split($given['start']);
            $data['all_day'] = $allDay;

            if (! isset($given['end'])) {
                if ($was !== null && $was['all_day'] === $allDay) {
                    $start = $allDay ? CarbonImmutable::parse($data['start_date'], 'UTC') : CarbonImmutable::parse("{$data['start_date']} {$data['start_time']}", $data['tzid']);
                    $end = $start->add($was['length']);
                    // All-day ends are inclusive on the form.
                    $data['end_date'] = ($allDay ? $end->subDay() : $end)->toDateString();
                    $data['end_time'] = $allDay ? '10:00' : $end->format('H:i');
                } elseif ($allDay) {
                    $data['end_date'] = $data['start_date'];
                    $data['end_time'] = '10:00';
                } else {
                    $end = CarbonImmutable::parse("{$data['start_date']} {$data['start_time']}", $data['tzid'])->addHour();
                    $data['end_date'] = $end->toDateString();
                    $data['end_time'] = $end->format('H:i');
                }
            }
        }

        if (isset($given['end'])) {
            $allDay = (bool) $data['all_day'];

            if ((strlen($given['end']) === 10) !== $allDay) {
                return $allDay
                    ? 'This event is all day, so end is a date (YYYY-MM-DD). To give it times, pass start as YYYY-MM-DDTHH:MM too.'
                    : 'This event has times, so end is YYYY-MM-DDTHH:MM. To make it all day, pass start as a date too.';
            }

            [$data['end_date'], $data['end_time']] = $this->split($given['end']);
        }

        if ($data['all_day']) {
            $data['start_time'] = $data['start_time'] ?? '09:00';
            $data['end_time'] = $data['end_time'] ?? '10:00';
        }

        if (! $single && array_intersect(array_keys($given), self::REPEAT_INPUTS) !== []) {
            $repeat = $data['repeat'];

            if (($repeat['custom'] ?? null) !== null && ! array_key_exists('repeat', $given)) {
                return 'This event repeats on a custom pattern that can\'t be adjusted piece by piece. Give `repeat` to replace it, or change it in Offing.';
            }

            if (array_key_exists('repeat', $given)) {
                $repeat = ['freq' => $given['repeat'] ?? 'none', 'interval' => 1, 'days' => [], 'ends' => 'never', 'count' => null, 'until' => null];
            }

            if (isset($given['repeat_every'])) {
                $repeat['interval'] = (int) $given['repeat_every'];
            }

            if (array_key_exists('repeat_days', $given)) {
                $repeat['days'] = array_values($given['repeat_days'] ?? []);
            }

            if (isset($given['repeat_count'])) {
                [$repeat['ends'], $repeat['count'], $repeat['until']] = ['count', (int) $given['repeat_count'], null];
            } elseif (isset($given['repeat_until'])) {
                [$repeat['ends'], $repeat['count'], $repeat['until']] = ['until', null, $given['repeat_until']];
            }

            if ($repeat['freq'] === 'none' && ! array_key_exists('repeat', $given)) {
                return 'Give `repeat` (daily, weekly, monthly or yearly) to make it repeat.';
            }

            unset($repeat['custom']);
            $data['repeat'] = $repeat;
        } elseif (($data['repeat']['custom'] ?? null) !== null) {
            // Keep an existing pattern the form can't express, as the app does.
            $data['repeat'] = ['freq' => 'custom'];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{all_day: bool, length: \DateInterval}
     */
    private function span(array $values): array
    {
        $allDay = (bool) $values['all_day'];
        $start = $allDay ? CarbonImmutable::parse($values['start_date'], 'UTC') : CarbonImmutable::parse("{$values['start_date']} {$values['start_time']}", $values['tzid']);
        $end = $allDay ? CarbonImmutable::parse($values['end_date'], 'UTC')->addDay() : CarbonImmutable::parse("{$values['end_date']} {$values['end_time']}", $values['tzid']);

        return ['all_day' => $allDay, 'length' => $start->diff($end)];
    }

    /**
     * @return array{0: string, 1: ?string} date, time
     */
    private function split(string $value): array
    {
        return strlen($value) === 10 ? [$value, null] : [substr($value, 0, 10), substr($value, 11, 5)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validated(array $data): array
    {
        return Validator::make($data, EventWriter::rules(), EventWriter::MESSAGES)->validate();
    }

    /**
     * The same new event from this user in the last couple of minutes: a
     * client retrying a call, not a second dentist appointment.
     *
     * @param  array<string, mixed>  $valid
     */
    private function recentTwin(User $user, array $valid): ?Event
    {
        $start = ($valid['all_day'] ?? false)
            ? CarbonImmutable::parse($valid['start_date'], 'UTC')
            : CarbonImmutable::parse($valid['start_date'].' '.$valid['start_time'], $valid['tzid']);

        return Event::query()
            ->where('calendar_id', (int) $valid['calendar_id'])
            ->whereNull('series_id')
            ->where('created_by_user_id', $user->id)
            ->where('title', trim($valid['title']))
            ->where('starts_at', $start->utc())
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_SECONDS))
            ->latest('id')
            ->first();
    }

    /**
     * @return list<string>
     */
    private function changedFields(Event $event): array
    {
        return array_values(array_unique(array_map(
            fn (string $column) => self::FIELD_NAMES[$column],
            array_keys(array_intersect_key($event->getChanges(), self::FIELD_NAMES)),
        )));
    }

    /** "“Swim” (event 12) on My calendar: Sun 25 Oct, 09:00–10:00, repeats every week." */
    private function summary(Event $event, User $user): string
    {
        $calendars = Agenda::visibleCalendars($user)->keyBy('id');
        $item = Agenda::present(new Occurrence($event, $event->starts_at, $event->ends_at), $user, $calendars);
        $repeat = $event->isRecurring() ? ', repeating: '.Repeat::describe($event->rrule, $event->tzid, $event->all_day) : '';
        $calendar = $calendars->get($event->calendar_id)->name ?? 'a calendar';

        return "“{$event->title}” (event {$event->id}) on {$calendar}: ".Text::when($item, $user->today()->year)."{$repeat}.";
    }

    private function privateNote(Event $event): string
    {
        return $event->isPrivate() && ! $this->includePrivate()
            ? ' It\'s private and this connection doesn\'t include private events, so from now on it will only see it as busy.'
            : '';
    }
}
