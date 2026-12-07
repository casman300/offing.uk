<?php

namespace App\Mcp\Tools;

use App\Mcp\Text;
use App\Mcp\Tools\Concerns\ReadsCalendar;
use App\Models\Event;
use App\Models\User;
use App\Support\Calendar\Agenda;
use App\Support\Calendar\EventWriter;
use App\Support\Calendar\Occurrence;
use App\Support\Calendar\Occurrences;
use App\Support\ConnectClaude\AccessLevel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Cancel an event, or one date of a repeating one, and undo either
 * (spec §12). Only listed for "Read, add and change". Deleting is soft, the
 * same as the app's (EventWriter), so `undo` puts it back exactly. Private
 * events the connection can't see into read as not found. Audited with ids
 * and the date key only.
 */
#[Name('delete_event')]
#[Title('Delete event')]
#[Description("Delete (cancel) an event by event_id — a repeating event goes with all its dates. To remove just one date of a repeating event, also give its occurrence key (from find). Deleting can be undone: call again with the same event_id (and occurrence) and undo: true. Confirm with the user before deleting a repeating event or a shared calendar's event.")]
#[IsDestructive]
class DeleteEvent extends Tool
{
    use ReadsCalendar;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->calendarOn($user) && $this->allows(AccessLevel::Edit);
    }

    public function handle(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->allows(AccessLevel::Edit)) {
            return $this->notAllowed(AccessLevel::Edit, 'delete events');
        }

        $data = $request->validate([
            'event_id' => ['required', 'integer'],
            'occurrence' => ['nullable', 'string', 'max:20'],
            'undo' => ['nullable', 'boolean'],
        ]);

        $id = (int) $data['event_id'];
        $event = $this->visibleEvent($user, $id, withTrashed: true);

        if ($event === null || $event->calendar === null) {
            return Response::error("No event {$id} that this connection can see — check the ids in get_briefing or find.");
        }

        if (! $event->calendar->editableBy($user)) {
            return Response::error("The user can't change events on {$event->calendar->name}: only its captains can.");
        }

        $undo = (bool) ($data['undo'] ?? false);
        $key = $data['occurrence'] ?? null;

        if ($key === null) {
            return $undo ? $this->restore($user, $event) : $this->delete($user, $event);
        }

        if ($event->trashed()) {
            return Response::error("Event {$id} is deleted. Undo that first (event_id {$id}, undo: true).");
        }

        if (! $event->isRecurring()) {
            return Response::error("Event {$id} doesn't repeat — leave out occurrence to delete it.");
        }

        return $undo ? $this->restoreOne($user, $event, $key) : $this->deleteOne($user, $event, $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->description('The event, e.g. 12 from "(event 12)".')->required(),
            'occurrence' => $schema->string()->description('Just this date of a repeating event, e.g. "2026-10-25T09:00:00" from "(event 12, occurrence 2026-10-25T09:00:00)".'),
            'undo' => $schema->boolean()->description('Put back an event (or date) deleted earlier.'),
        ];
    }

    private function delete(User $user, Event $event): Response
    {
        if ($event->trashed()) {
            return Response::text("“{$event->title}” (event {$event->id}) was already deleted. To put it back: event_id {$event->id}, undo: true.");
        }

        EventWriter::delete($event);
        $this->audit($user, 'event.deleted', $event, array_filter([
            'recurring' => $event->isRecurring(),
            'series_id' => $event->series_id,
            'occurrence' => $event->recurrence_id,
        ], fn ($v) => $v !== null));

        $what = $event->isRecurring() ? ' and all its dates' : ($event->isOverride() ? " (that date of event {$event->series_id})" : '');

        return Response::text("Deleted “{$event->title}” (event {$event->id}){$what}. To undo: event_id {$event->id}, undo: true.");
    }

    private function restore(User $user, Event $event): Response
    {
        if (! $event->trashed()) {
            return Response::text("“{$event->title}” (event {$event->id}) isn't deleted — nothing to undo.");
        }

        if ($event->isOverride() && $event->series === null) {
            return Response::error("Event {$event->id} was one date of a series that's been deleted. Undo the series first (event_id {$event->series_id}, undo: true).");
        }

        EventWriter::restore($event);
        $this->audit($user, 'event.restored', $event, array_filter(['series_id' => $event->series_id, 'occurrence' => $event->recurrence_id], fn ($v) => $v !== null));

        return Response::text("Put back “{$event->title}” (event {$event->id}): ".$this->when($user, $event).'.');
    }

    private function deleteOne(User $user, Event $series, string $key): Response
    {
        if (in_array($key, $series->exdates ?? [], true)) {
            return Response::text("That date ({$key}) of “{$series->title}” was already removed. To put it back: event_id {$series->id}, occurrence {$key}, undo: true.");
        }

        // A date edited on its own is its own event: deleting it removes the date.
        $override = $series->overrides()->where('recurrence_id', $key)->first();

        if ($override === null && Occurrences::find($series, $key) === null) {
            return Response::error("Event {$series->id} has no date {$key} — use find with event_id to see its dates and their occurrence keys.");
        }

        if ($override !== null) {
            EventWriter::delete($override->setRelation('series', $series));
        } else {
            EventWriter::skip($series, $key);
        }

        $this->audit($user, 'event.occurrence_deleted', $series, ['occurrence' => $key]);

        return Response::text("Removed just that date ({$key}) of “{$series->title}” (event {$series->id}); the other dates are unchanged. To undo: event_id {$series->id}, occurrence {$key}, undo: true.");
    }

    private function restoreOne(User $user, Event $series, string $key): Response
    {
        if (! in_array($key, $series->exdates ?? [], true)) {
            return Response::text("That date ({$key}) of “{$series->title}” isn't removed — nothing to undo.");
        }

        $override = $series->overrides()->onlyTrashed()->where('recurrence_id', $key)->latest('deleted_at')->first();

        if ($override !== null) {
            EventWriter::restore($override->setRelation('series', $series));
        } else {
            EventWriter::unskip($series, $key);
        }

        $this->audit($user, 'event.occurrence_restored', $series, ['occurrence' => $key]);

        return Response::text("Put back that date ({$key}) of “{$series->title}” (event {$series->id}).");
    }

    private function when(User $user, Event $event): string
    {
        $item = Agenda::present(new Occurrence($event, $event->starts_at, $event->ends_at), $user, Agenda::visibleCalendars($user)->keyBy('id'));

        return Text::when($item, $user->today()->year);
    }
}
