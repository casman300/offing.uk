<?php

namespace App\Mcp\Tools\Concerns;

use App\Features\Calendar as CalendarFeature;
use App\Features\ConnectClaude;
use App\Mcp\Text;
use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use App\Support\Calendar\Agenda;
use App\Support\Calendar\Occurrence;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Laravel\Pennant\Feature;

/**
 * Calendar events for an AI connection (spec §12): on only when the user
 * has both `connect-claude` and `calendar`, and seen through the grant's
 * "include my private events" switch — off, even the user's own private
 * events are Busy blocks (or absent when free), exactly as a Partner sees
 * them. Visibility itself is Agenda's, which goes through Calendar::visibleTo().
 */
trait ReadsCalendar
{
    use ActsForGrant;

    protected function calendarOn(User $user): bool
    {
        $features = Feature::for($user);

        return $features->active(ConnectClaude::class) && $features->active(CalendarFeature::class);
    }

    /** The grant's private-events switch; no grant reads as off. */
    protected function includePrivate(): bool
    {
        return (bool) $this->grant()?->include_private;
    }

    /** An event this connection may see the details of, or null — never "it exists but…". */
    protected function visibleEvent(User $user, int $id, bool $withTrashed = false): ?Event
    {
        return Agenda::visibleEvent($user, $id, $this->includePrivate(), $withTrashed);
    }

    /**
     * "- My calendar (calendar 3): just you, you can add to it"
     */
    protected function calendarLine(Calendar $calendar, User $user): string
    {
        $who = $calendar->isCrewCalendar() ? "shared with {$calendar->ownerLabel()}" : 'just you';
        $edit = $calendar->editableBy($user) ? 'you can add to it' : 'read only for you (captains only)';

        return "- {$calendar->name} (calendar {$calendar->id}): {$who}, {$edit}";
    }

    /**
     * @param  EloquentCollection<int, Calendar>  $calendars
     * @param  Collection<int, Occurrence>  $occurrences
     * @return Collection<int, string>
     */
    protected function occurrenceLines(User $user, EloquentCollection $calendars, Collection $occurrences): Collection
    {
        $byId = $calendars->keyBy('id');
        $thisYear = $user->today()->year;

        return $occurrences->map(fn (Occurrence $o) => Text::occurrence(
            Agenda::present($o, $user, $byId, ownPrivate: $this->includePrivate()),
            $byId->get($o->event->calendar_id)?->name,
            $thisYear,
        ));
    }
}
