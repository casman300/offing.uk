<?php

namespace App\Support\Calendar;

use App\Models\Calendar;
use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saving, deleting and skipping events — one path for the app's form and
 * an AI connection's `save_event`/`delete_event` (spec §12), so the two
 * can't disagree about what a valid event is or what editing one date of a
 * series does.
 *
 * Input is the event form's shape: wall-clock date + time in `tzid`, all-day
 * end dates inclusive, and `repeat` as the form's fields (never a raw RRULE:
 * Repeat builds it, sabre expands it).
 */
final class EventWriter
{
    public const MESSAGES = [
        'repeat.count.required_if' => 'How many times?',
        'repeat.until.required_if' => 'Until when?',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'calendar_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'all_day' => ['boolean'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'required_unless:all_day,true', 'date_format:H:i'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'end_time' => ['nullable', 'required_unless:all_day,true', 'date_format:H:i'],
            'tzid' => ['required', 'timezone:all'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'private' => ['boolean'],
            'free' => ['boolean'],
            'repeat' => ['array'],
            'repeat.freq' => ['required', Rule::in(['none', 'custom', ...array_keys(Repeat::FREQS)])],
            'repeat.interval' => ['nullable', 'integer', 'between:1,99'],
            'repeat.days' => ['nullable', 'array'],
            'repeat.days.*' => [Rule::in(Repeat::DAYS)],
            'repeat.ends' => ['nullable', Rule::in(['never', 'count', 'until'])],
            'repeat.count' => ['nullable', 'integer', 'between:1,999', 'required_if:repeat.ends,count'],
            'repeat.until' => ['nullable', 'date_format:Y-m-d', 'required_if:repeat.ends,until'],
        ];
    }

    /**
     * The form's fields for an event, or for one date of it.
     *
     * @return array<string, mixed>
     */
    public static function values(Event $model, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $start = $model->all_day ? $startsAt->utc() : $startsAt->setTimezone($model->tzid);
        // All-day ends are exclusive in storage, inclusive on the form.
        $end = $model->all_day ? $endsAt->utc()->subDay() : $endsAt->setTimezone($model->tzid);

        return [
            'calendar_id' => $model->calendar_id,
            'title' => $model->title,
            'all_day' => $model->all_day,
            'start_date' => $start->toDateString(),
            'start_time' => $model->all_day ? '09:00' : $start->format('H:i'),
            'end_date' => $end->toDateString(),
            'end_time' => $model->all_day ? '10:00' : $end->format('H:i'),
            'tzid' => $model->tzid,
            'location' => $model->location ?? '',
            'description' => $model->description ?? '',
            'private' => $model->isPrivate(),
            'free' => $model->transparency === Event::FREE,
            'repeat' => Repeat::fields($model->rrule, $model->tzid, $model->all_day),
        ];
    }

    /**
     * Save validated form data onto an event — new, existing, or a new
     * override (one date of a series: `series_id` + `recurrence_id` set).
     *
     * @param  array<string, mixed>  $data  validated against rules()
     * @return bool whether the series' pattern changed, which resets its skipped and edited dates
     */
    public static function save(Event $event, array $data, User $user): bool
    {
        // One date of a series stays on the series' calendar and doesn't repeat.
        $single = $event->isOverride();
        $calendar = $single ? $event->series?->calendar : Calendar::query()->find((int) $data['calendar_id']);
        if ($calendar === null || ! Calendar::query()->visibleTo($user)->whereKey($calendar->id)->exists() || ! $calendar->editableBy($user)) {
            throw ValidationException::withMessages(['calendar_id' => 'Pick one of your calendars.']);
        }

        $allDay = (bool) ($data['all_day'] ?? false);
        $tzid = $data['tzid'];

        if ($allDay) {
            $start = CarbonImmutable::parse($data['start_date'], 'UTC');
            $end = CarbonImmutable::parse($data['end_date'], 'UTC')->addDay();
        } else {
            $start = CarbonImmutable::parse($data['start_date'].' '.$data['start_time'], $tzid);
            $end = CarbonImmutable::parse($data['end_date'].' '.$data['end_time'], $tzid);
        }

        if ($end <= $start) {
            throw ValidationException::withMessages(['end_date' => 'It needs to end after it starts.']);
        }

        $repeat = $single ? ['freq' => 'none'] : ($data['repeat'] ?? ['freq' => 'none']);
        if ($repeat['freq'] === 'custom') {
            // An existing pattern the form can't show — keep it as it was.
            $rrule = $event->rrule;
        } else {
            $rrule = Repeat::rrule($repeat, $start, $allDay, $tzid);
        }

        if ($rrule !== null && ($repeat['ends'] ?? 'never') === 'until' && ($repeat['until'] ?? '') < $data['start_date']) {
            throw ValidationException::withMessages(['repeat.until' => 'The last date can’t be before it starts.']);
        }

        // Skipped dates belong to the old pattern; a new start or pattern drops them.
        $patternChanged = ! $event->exists || $rrule !== $event->rrule || ! $start->equalTo($event->starts_at) || $allDay !== $event->all_day || $tzid !== $event->tzid;

        $event->fill([
            'title' => trim($data['title']),
            'description' => filled($data['description'] ?? null) ? $data['description'] : null,
            'location' => filled($data['location'] ?? null) ? trim($data['location']) : null,
            'starts_at' => $start->utc(),
            'ends_at' => $end->utc(),
            'tzid' => $tzid,
            'all_day' => $allDay,
            'rrule' => $rrule,
            'exdates' => $patternChanged ? null : $event->exdates,
            'visibility' => ($data['private'] ?? false) ? Event::PRIVATE : Event::NORMAL,
            'transparency' => ($data['free'] ?? false) ? Event::FREE : Event::BUSY,
        ]);
        $event->calendar()->associate($calendar);

        if ($event->exists && $event->isDirty()) {
            $event->sequence++;
        }

        DB::transaction(function () use ($event, $patternChanged) {
            $event->save();

            // Edited dates belong to the old pattern too.
            if ($patternChanged && $event->isRecurring()) {
                $event->overrides()->delete();
            } elseif ($event->isRecurring()) {
                $event->overrides()->update(['calendar_id' => $event->calendar_id]);
            }
        });

        return $patternChanged;
    }

    /**
     * A new override for one date of a series (iCal RECURRENCE-ID), not yet
     * saved — pass it to save() with that date's values.
     */
    public static function newOverride(Event $series, string $key, User $user): Event
    {
        $override = new Event(['created_by_user_id' => $user->id]);
        $override->series()->associate($series);
        $override->recurrence_id = $key;

        return $override;
    }

    /** Soft delete, with undo. Deleting an edited date deletes that date, not just the edit. */
    public static function delete(Event $event): void
    {
        DB::transaction(function () use ($event) {
            if ($event->isOverride() && $event->series !== null) {
                $event->series->exdates = array_values(array_unique([...($event->series->exdates ?? []), (string) $event->recurrence_id]));
                $event->series->sequence++;
                $event->series->save();
            }
            $event->delete();
        });
    }

    public static function restore(Event $event): void
    {
        DB::transaction(function () use ($event) {
            if ($event->isOverride() && $event->series !== null) {
                $event->series->exdates = array_values(array_diff($event->series->exdates ?? [], [(string) $event->recurrence_id])) ?: null;
                $event->series->save();
            }
            $event->restore();
        });
    }

    /** Drop one date from a series — "delete just this one" (an EXDATE). */
    public static function skip(Event $series, string $key): void
    {
        $series->exdates = array_values(array_unique([...($series->exdates ?? []), $key]));
        $series->sequence++;
        $series->save();
    }

    /** Put a skipped date back. */
    public static function unskip(Event $series, string $key): void
    {
        $series->exdates = array_values(array_diff($series->exdates ?? [], [$key])) ?: null;
        $series->sequence++;
        $series->save();
    }
}
