<?php

namespace App\Mcp\Tools;

use App\Features\BirthdayEngine;
use App\Features\Crews;
use App\Features\Shipshape;
use App\Mcp\Text;
use App\Mcp\Tools\Concerns\ReadsCalendar;
use App\Models\Calendar;
use App\Models\Chore;
use App\Models\ChoreEntry;
use App\Models\ChoreList;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Event;
use App\Models\Person;
use App\Models\User;
use App\Support\Briefing;
use App\Support\Calendar\Agenda;
use App\Support\Calendar\Occurrence;
use App\Support\Calendar\Occurrences;
use App\Support\Calendar\Repeat;
use App\Support\Shipshape\Board;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Pennant\Feature;

/**
 * The one broad read after the briefing (spec §12): any mix of free text,
 * a date range, a person, a crew or a chore. Filters narrow each other.
 * It sees exactly what the user sees in the app, and only the parts whose
 * feature is on for them — events through the grant's private switch.
 */
#[Name('find')]
#[Title('Find')]
#[Description("Look things up in Offing. Combine any of: text (matches event titles, places and notes, people's names and notes, chores, chore lists and crews), from/to dates (events, birthdays and chores due in that range), person_id (everything about one person, and events mentioning them), crew_id (a crew's members with member ids, its chores and its calendars' events), calendar_id (events on one calendar), event_id (one event in full, with its next dates and their occurrence keys), chore_id (one chore with its recent log entries and entry ids, needed to undo one). Use the ids from get_briefing. Events with no dates given: the next 365 days for text or person_id, otherwise the next 30.")]
#[IsReadOnly]
#[IsIdempotent]
class Find extends Tool
{
    use ReadsCalendar;

    /** Per section, so one call stays small. */
    public const MAX_LINES = 50;

    /** Longest date range in one call. */
    public const MAX_DAYS = 366;

    public const LOG_ENTRIES = 10;

    /** Days of events when only text or a person is given; 30 otherwise. */
    public const EVENT_SEARCH_DAYS = 365;

    /** Upcoming dates listed for one repeating event. */
    public const NEXT_DATES = 5;

    public function handle(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = $user->today();

        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'person_id' => ['nullable', 'integer'],
            'crew_id' => ['nullable', 'integer'],
            'chore_id' => ['nullable', 'integer'],
            'calendar_id' => ['nullable', 'integer'],
            'event_id' => ['nullable', 'integer'],
        ], [
            'to.after_or_equal' => '`to` must be on or after `from`.',
        ]);

        $text = filled($data['text'] ?? null) ? trim($data['text']) : null;
        [$from, $to] = $this->range($data['from'] ?? null, $data['to'] ?? null, $today);

        if ($text === null && $from === null && ! isset($data['person_id']) && ! isset($data['crew_id']) && ! isset($data['chore_id']) && ! isset($data['calendar_id']) && ! isset($data['event_id'])) {
            return Response::error('Give at least one of text, from/to, person_id, crew_id, calendar_id, event_id or chore_id. For an overview, call get_briefing.');
        }

        if ($from !== null && $from->diffInDays($to) > self::MAX_DAYS) {
            return Response::error('That range is too long — ask for '.self::MAX_DAYS.' days or fewer at a time.');
        }

        $features = Feature::for($user);
        $people = $features->active(BirthdayEngine::class);
        $chores = $features->active(Shipshape::class);
        $crews = $features->active(Crews::class);
        $events = $this->calendarOn($user);

        $crew = null;
        if (isset($data['crew_id'])) {
            $crew = $crews ? $this->crew($user, (int) $data['crew_id']) : null;

            if ($crew === null) {
                return Response::error("No crew {$data['crew_id']} — check the ids in get_briefing.");
            }
        }

        $calendar = null;
        if (isset($data['calendar_id'])) {
            $calendar = $events ? Agenda::visibleCalendars($user)->firstWhere('id', (int) $data['calendar_id']) : null;

            if ($calendar === null) {
                return Response::error("No calendar {$data['calendar_id']} — check the ids in get_briefing.");
            }
        }

        $sections = [];
        $person = null;

        if (isset($data['person_id'])) {
            $person = $people ? $user->people()->find((int) $data['person_id']) : null;
            $sections[] = $person ? $this->person($person, $today) : "No person {$data['person_id']} in the user's address book.";
        }

        if (isset($data['event_id'])) {
            $event = $events ? $this->visibleEvent($user, (int) $data['event_id']) : null;
            $sections[] = $event ? $this->event($event, $user) : "No event {$data['event_id']} that this connection can see.";
        }

        if ($events && ($text !== null || $from !== null || $calendar !== null || $crew !== null || $person !== null)) {
            $sections[] = $this->eventsMatching($user, $today, $text, $from, $to, $calendar, $crew, $person);
        }

        if (isset($data['chore_id'])) {
            $chore = $chores ? $this->viewableChore($user, (int) $data['chore_id']) : null;
            $sections[] = $chore ? $this->chore($chore, $user, $today) : "No chore {$data['chore_id']} on the user's lists.";
        }

        if ($crew !== null) {
            $sections[] = $this->crewMembers($crew, $user);
        }

        if ($crews && $text !== null && $crew === null) {
            $sections[] = $this->crewsMatching($user, $text);
        }

        if ($people && $crew === null && ($text !== null || $from !== null)) {
            $sections[] = $from !== null
                ? $this->birthdaysBetween($user, $from, $to, $text)
                : $this->peopleMatching($user, $text);
        }

        if ($chores && ($text !== null || $from !== null || $crew !== null)) {
            $sections[] = $this->choresMatching($user, $today, $text, $from, $to, $crew);
        }

        $sections = array_filter($sections);

        return Response::text($sections === [] ? 'Nothing found.' : implode("\n\n", $sections));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('Words to look for, e.g. "Sue" or "bins".'),
            'from' => $schema->string()->description('Start date, YYYY-MM-DD. With only `from`, the range runs 30 days.'),
            'to' => $schema->string()->description('End date, YYYY-MM-DD, inclusive. With only `to`, the range starts today.'),
            'person_id' => $schema->integer()->description('A person id, e.g. 12 from "(person 12)".'),
            'crew_id' => $schema->integer()->description('A crew id, e.g. 3 from "(crew 3)".'),
            'chore_id' => $schema->integer()->description('A chore id, e.g. 4 from "(chore 4)".'),
            'calendar_id' => $schema->integer()->description('A calendar id, e.g. 3 from "(calendar 3)".'),
            'event_id' => $schema->integer()->description('An event id, e.g. 12 from "(event 12)".'),
        ];
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function range(?string $from, ?string $to, CarbonImmutable $today): array
    {
        if ($from === null && $to === null) {
            return [null, null];
        }

        $from = $from !== null ? CarbonImmutable::parse($from, 'UTC') : CarbonImmutable::parse($today->toDateString(), 'UTC');
        $to = $to !== null ? CarbonImmutable::parse($to, 'UTC') : $from->addDays(30);

        return [$from, $to];
    }

    /**
     * Events in a range, optionally on one calendar or a crew's calendars,
     * matching text and/or mentioning a person (by name, until tagging
     * lands). Dates are the user's local days.
     */
    private function eventsMatching(User $user, CarbonImmutable $today, ?string $text, ?CarbonImmutable $from, ?CarbonImmutable $to, ?Calendar $calendar, ?Crew $crew, ?Person $person): string
    {
        $tz = $user->timezone ?? User::DEFAULT_TIMEZONE;
        $start = $from !== null ? CarbonImmutable::parse($from->toDateString(), $tz) : $today;
        $end = $to !== null
            ? CarbonImmutable::parse($to->toDateString(), $tz)->addDay()
            : $start->addDays($text !== null || $person !== null ? self::EVENT_SEARCH_DAYS : 30);

        $calendars = Agenda::visibleCalendars($user);
        if ($calendar !== null) {
            $calendars = $calendars->where('id', $calendar->id)->values();
        } elseif ($crew !== null) {
            $calendars = $calendars->filter(fn (Calendar $c) => $c->isCrewCalendar() && (int) $c->owner_id === $crew->id)->values();
        }

        $words = $text ?? $person?->name;
        $occurrences = $words === null
            ? Agenda::occurrences($user, $calendars, $start, $end, $this->includePrivate())
            : Agenda::search($user, $calendars, $start, $end, $words, $this->includePrivate());

        if ($text !== null && $person !== null) {
            $occurrences = $occurrences->filter(fn (Occurrence $o) => Str::contains(
                implode(' ', [$o->event->title, $o->event->location, $o->event->description]), $person->name, ignoreCase: true,
            ))->values();
        }

        $heading = 'Events '.collect([
            $calendar !== null ? "on {$calendar->name}" : null,
            $crew !== null && $calendar === null ? "on {$crew->name}'s calendars" : null,
            $person !== null ? "mentioning “{$person->name}”" : null,
            $text !== null ? "matching “{$text}”" : null,
            $start->format('D j M Y').' – '.$end->subDay()->format('D j M Y'),
        ])->filter()->implode(', ');

        $lines = $this->occurrenceLines($user, $calendars, $occurrences);

        return $lines->isEmpty() ? "{$heading}: none." : "{$heading}:\n".Text::capped($lines, self::MAX_LINES);
    }

    /** One event in full: when, pattern, next dates (with occurrence keys), calendar, place, notes, flags. */
    private function event(Event $event, User $user): string
    {
        $tz = $user->timezone ?? User::DEFAULT_TIMEZONE;
        $calendars = Agenda::visibleCalendars($user);
        $calendar = $calendars->firstWhere('id', $event->calendar_id);
        $thisYear = $user->today()->year;
        $first = Agenda::present(new Occurrence($event, $event->starts_at, $event->ends_at), $user, $calendars->keyBy('id'), ownPrivate: $this->includePrivate());

        $lines = ["{$event->title} (event {$event->id})"];
        $lines[] = ($event->isRecurring() ? 'First date: ' : 'When: ').Text::when($first, $thisYear)
            .(! $event->all_day && $event->tzid !== $tz ? " (set in {$event->tzid})" : '').'.';

        if ($event->isRecurring()) {
            $lines[] = 'Repeats: '.Repeat::describe($event->rrule, $event->tzid, $event->all_day).'.';
            $from = $user->today();
            $next = collect(Occurrences::of($event, $from, $from->addYears(2)))->take(self::NEXT_DATES);
            $lines[] = $next->isEmpty() ? 'No dates still to come.' : "Next dates (pass the occurrence to save_event or delete_event to change just that one):\n".$next
                ->map(fn (Occurrence $o) => '- '.Text::when(Agenda::present($o, $user, $calendars->keyBy('id'), ownPrivate: $this->includePrivate()), $thisYear).' (occurrence '.Occurrences::exdateKey($event, $o->start).')')
                ->implode("\n");

            if (! empty($event->exdates)) {
                $lines[] = 'Skipped dates: '.implode(', ', $event->exdates).'.';
            }
        }

        if ($event->isOverride()) {
            $lines[] = "One date of a series (event {$event->series_id}), edited on its own: it replaces the occurrence {$event->recurrence_id}.";
        }

        $lines[] = $calendar !== null ? 'Calendar: '.ltrim($this->calendarLine($calendar, $user), '- ').'.' : 'Calendar: unknown.';
        $lines[] = filled($event->location) ? "Where: {$event->location}." : 'Where: not set.';
        $lines[] = filled($event->description) ? "Notes: {$event->description}" : 'Notes: none.';
        $lines[] = ($event->isPrivate() ? 'Private: yes — only the user sees what it is; others see "Busy".' : 'Private: no.')
            .' Shown as: '.($event->transparency === Event::FREE ? 'free.' : 'busy.');

        return implode("\n", $lines);
    }

    private function crew(User $user, int $id): ?Crew
    {
        return CrewMember::query()->active()->where('user_id', $user->id)->where('crew_id', $id)->with('crew')->first()?->crew;
    }

    private function viewableChore(User $user, int $id): ?Chore
    {
        $chore = Chore::query()->with('list.owner')->find($id);

        return $chore?->list?->viewableBy($user) ? $chore : null;
    }

    private function person(Person $person, CarbonImmutable $today): string
    {
        $birthday = $person->birthday();
        $lines = ["{$person->name} (person {$person->id})"];

        if ($birthday->hasDate()) {
            $date = $this->dayMonth($birthday->day, $birthday->month, 'F').($birthday->year !== null ? " {$birthday->year}" : ', year unknown');
            $days = $birthday->daysUntil($today);
            $next = Text::date($birthday->nextOccurrence($today));
            $when = match ($days) {
                0 => 'today',
                1 => 'tomorrow',
                default => "in {$days} days",
            };
            $age = $birthday->age($today);
            $lines[] = "Birthday: {$date}. Next: {$next}, {$when}".($birthday->turns($today) !== null ? ", turns {$birthday->turns($today)}" : '').'.';
            $lines[] = $age !== null ? "Age: {$age}." : 'Age: unknown.';
        } elseif ($birthday->isYearOnly()) {
            $lines[] = "Born {$birthday->year}, date unknown (about {$birthday->approximateAge($today)}).";
        } else {
            $lines[] = 'Birthday: not set.';
        }

        $lines[] = filled($person->notes) ? "Notes: {$person->notes}" : 'Notes: none.';

        return implode("\n", $lines);
    }

    private function chore(Chore $chore, User $user, CarbonImmutable $today): string
    {
        $row = Board::chore($chore, $user, $today);
        $every = $chore->every === 1 ? $chore->unit : "{$chore->every} {$chore->unit}s";
        $how = $chore->isFixed() ? "on a fixed schedule, every {$every}" : "every {$every} after it's last done";

        $lines = [
            ltrim(Text::chore($row, $chore->list->name), '- '),
            'Repeats '.$how.'.'.(filled($chore->area) ? " Area: {$chore->area}." : ''),
        ];

        if (filled($chore->notes)) {
            $lines[] = "Notes: {$chore->notes}";
        }

        if ($chore->list->isCrewList()) {
            $members = $chore->list->assignableMembers()
                ->map(fn (CrewMember $m) => "{$m->displayName()} (member {$m->id})".($m->user_id === $user->id ? ' — you' : ''))
                ->implode(', ');
            $lines[] = "Can be done by: {$members}.";
        }

        $entries = $chore->entries()->latest('id')->limit(self::LOG_ENTRIES)->get();
        $lines[] = $entries->isEmpty() ? 'Log: nothing yet.' : "Log, newest first:\n".$entries->map(function (ChoreEntry $e) {
            $what = $e->kind === ChoreEntry::DONE ? 'done' : 'skipped';
            $reason = $e->reason ? " ({$e->reason})" : '';
            $voided = $e->voided_at !== null ? ' — undone' : '';
            $via = $e->via === 'ai' ? ', via an AI assistant' : '';

            return "- {$what} ".CarbonImmutable::parse($e->done_on)->format('D j M Y')." by {$e->done_by_name}{$reason} (entry {$e->id}{$via}){$voided}";
        })->implode("\n");

        return implode("\n", $lines);
    }

    private function crewMembers(Crew $crew, User $user): string
    {
        $members = $crew->activeMembers()->with(['user:id,name', 'person:id,name'])->orderBy('joined_at')->get()
            ->map(fn (CrewMember $m) => "- {$m->displayName()} (member {$m->id}): ".Str::ucfirst($m->role).($m->user_id === $user->id ? ' — you' : ''));

        return "{$crew->name} (crew {$crew->id}) aboard:\n".$members->implode("\n");
    }

    private function crewsMatching(User $user, string $text): ?string
    {
        $matches = $user->crewMemberships()->with('crew')->get()
            ->pluck('crew')->filter()
            ->filter(fn (Crew $crew) => Str::contains($crew->name, $text, ignoreCase: true));

        return $matches->isEmpty() ? null : "Crews:\n".$matches->map(fn (Crew $c) => "- {$c->name} (crew {$c->id})")->implode("\n");
    }

    private function peopleMatching(User $user, string $text): string
    {
        $like = '%'.addcslashes($text, '%_\\').'%';
        $matches = $user->people()
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('notes', 'like', $like))
            ->orderBy('name')->get();

        if ($matches->isEmpty()) {
            return "People matching “{$text}”: none.";
        }

        $lines = $matches->map(function (Person $p) use ($text) {
            $birthday = $p->birthday();
            $when = $birthday->hasDate() ? ', birthday '.$this->dayMonth($birthday->day, $birthday->month, 'M') : '';
            $note = ! Str::contains($p->name, $text, ignoreCase: true) ? ' — matched in notes' : '';

            return "- {$p->name} (person {$p->id}){$when}{$note}";
        });

        return "People matching “{$text}”:\n".Text::capped($lines, self::MAX_LINES);
    }

    private function birthdaysBetween(User $user, CarbonImmutable $from, CarbonImmutable $to, ?string $text): string
    {
        $rows = collect();

        foreach ($user->people()->whereNotNull('birth_day')->whereNotNull('birth_month')->get() as $person) {
            if ($text !== null && ! Str::contains($person->name.' '.$person->notes, $text, ignoreCase: true)) {
                continue;
            }

            for ($year = $from->year; $year <= $to->year; $year++) {
                $on = $person->birthday()->observedIn($year);

                if ($on->betweenIncluded($from, $to)) {
                    $turns = $person->birth_year !== null ? ', turns '.($year - $person->birth_year) : '';
                    $rows->push(['on' => $on, 'line' => '- '.Text::date($on)." {$year}: {$person->name} (person {$person->id}){$turns}"]);
                }
            }
        }

        $heading = 'Birthdays '.Text::date($from).' – '.Text::date($to).($text !== null ? " matching “{$text}”" : '');

        return $rows->isEmpty()
            ? "{$heading}: none."
            : "{$heading}:\n".Text::capped($rows->sortBy('on')->pluck('line'), self::MAX_LINES);
    }

    private function choresMatching(User $user, CarbonImmutable $today, ?string $text, ?CarbonImmutable $from, ?CarbonImmutable $to, ?Crew $crew): string
    {
        $lists = Board::visibleLists($user);

        if ($crew !== null) {
            $lists = $lists->filter(fn (ChoreList $l) => $l->isCrewList() && (int) $l->owner_id === $crew->id)->values();
        }

        $listNames = $lists->pluck('name', 'id');
        $rows = Briefing::chores($user, $lists, $today, ['overdue', 'today', 'soon', 'later', 'nodate'])
            ->filter(fn (array $c) => $text === null || Str::contains(
                implode(' ', [$c['title'], $c['area'], $c['notes'], $listNames[$c['list_id']]]), $text, ignoreCase: true,
            ))
            ->filter(fn (array $c) => $from === null || ($c['due_on'] !== null && CarbonImmutable::parse($c['due_on'], 'UTC')->betweenIncluded($from, $to)));

        $heading = collect([
            $crew !== null ? "on {$crew->name}'s lists" : null,
            $text !== null ? "matching “{$text}”" : null,
            $from !== null ? 'due '.Text::date($from).' – '.Text::date($to) : null,
        ])->filter()->implode(', ');

        return $rows->isEmpty()
            ? "Chores {$heading}: none."
            : "Chores {$heading}:\n".Text::capped($rows->map(fn (array $c) => Text::chore($c, $listNames[$c['list_id']])), self::MAX_LINES);
    }

    /** "25 October" / "25 Oct" — a birthday without its year. */
    private function dayMonth(int $day, int $month, string $monthFormat): string
    {
        return $day.' '.CarbonImmutable::create(2000, $month, 1)->format($monthFormat);
    }
}
