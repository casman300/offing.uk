<?php

namespace App\Mcp;

use Carbon\CarbonImmutable;

/**
 * The compact lines every Offing tool returns, so the briefing, `find` and
 * the write tools describe a chore or a date the same way (spec §12).
 */
final class Text
{
    /** UK style, as the server instructions ask: "Sat 25 Oct". */
    public static function date(\DateTimeInterface|string $date): string
    {
        return CarbonImmutable::parse($date)->format('D j M');
    }

    public static function days(int $days): string
    {
        return $days === 1 ? '1 day' : "{$days} days";
    }

    /**
     * "- Bins (chore 4, Home): due Tue 20 Oct, 2 days late — Sam's turn"
     *
     * @param  array<string, mixed>  $chore  a Board::chore() row
     */
    public static function chore(array $chore, string $listName): string
    {
        $due = $chore['due_on'] === null ? 'needs a date' : 'due '.self::date($chore['due_on']);
        $late = ($chore['days'] ?? 0) < 0 ? ', '.self::days(abs((int) $chore['days'])).' late' : '';
        $who = match (true) {
            $chore['who'] === null => '',
            $chore['who']['is_me'] => ' — your turn',
            default => " — {$chore['who']['name']}'s turn",
        };

        return "- {$chore['title']} (chore {$chore['id']}, {$listName}): {$due}{$late}{$who}";
    }

    /**
     * Cap a list so one call stays small; the rest are counted, not listed.
     *
     * @param  iterable<string>  $lines
     */
    public static function capped(iterable $lines, int $max): string
    {
        $lines = collect($lines)->values();
        $more = $lines->count() > $max ? "\n…and ".($lines->count() - $max).' more — narrow the search to see them.' : '';

        return $lines->take($max)->implode("\n").$more;
    }

    /**
     * When an occurrence happens, from an Agenda::present() row (wall-clock
     * in the viewer's zone; all-day ends exclusive): "Sun 25 Oct, 09:00–10:00",
     * "Sat 31 Oct – Sun 1 Nov, all day". The year is added when it isn't
     * `$thisYear`.
     *
     * @param  array<string, mixed>  $item
     */
    public static function when(array $item, int $thisYear): string
    {
        $start = CarbonImmutable::parse($item['start'], 'UTC');
        $end = CarbonImmutable::parse($item['end'], 'UTC');
        $day = fn (CarbonImmutable $d) => self::date($d).($d->year !== $thisYear ? ' '.$d->year : '');

        if ($item['all_day']) {
            $last = $end->subDay();

            return $last->lessThanOrEqualTo($start) ? $day($start).', all day' : $day($start).' – '.$day($last).', all day';
        }

        return $start->isSameDay($end)
            ? $day($start).', '.$start->format('H:i').'–'.$end->format('H:i')
            : $day($start).' '.$start->format('H:i').' – '.$day($end).' '.$end->format('H:i');
    }

    /**
     * One occurrence as a line, with the ids save_event and delete_event take:
     * "- Sun 25 Oct, 09:00–10:00: Swim (event 12, occurrence 2026-10-25T09:00:00, My calendar) at Pool — repeats, private".
     * A Busy block has no title, place or id: "- Sun 25 Oct, 09:00–10:00: Busy — private, details hidden (Home)".
     *
     * @param  array<string, mixed>  $item  an Agenda::present() row
     */
    public static function occurrence(array $item, ?string $calendarName, int $thisYear): string
    {
        $when = self::when($item, $thisYear);
        $calendar = $calendarName ?? 'a calendar';

        if ($item['busy_block']) {
            return "- {$when}: Busy — private, details hidden ({$calendar})";
        }

        $ids = "event {$item['event_id']}".($item['recurring'] && ! $item['override'] ? ", occurrence {$item['occurrence']}" : '');
        $where = filled($item['location']) ? " at {$item['location']}" : '';
        $flags = array_filter([
            $item['recurring'] ? 'repeats' : null,
            $item['override'] ? 'one date of a series, edited on its own' : null,
            $item['private'] ? 'private' : null,
            $item['free'] ? 'shown as free' : null,
        ]);

        return "- {$when}: {$item['title']} ({$ids}, {$calendar}){$where}".($flags === [] ? '' : ' — '.implode(', ', $flags));
    }
}
