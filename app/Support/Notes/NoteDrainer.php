<?php

namespace App\Support\Notes;

use App\Features\Notes;
use App\Models\NoteRecipient;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Support\Push\PushSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Sends "Sam left you a note." (spec §27), inside `reminders:drain`.
 *
 * - Push only. No email per note: the note is already on the Dashboard,
 *   and a scribble doesn't belong in an inbox. No push device → skipped.
 * - Never the note's content: lock screens are seen by other people.
 * - Coalesced per sender: everything pending from Sam goes as one alert
 *   ("Sam left you 3 notes."), and nothing more from Sam for 10 minutes
 *   after an alert went out.
 * - Re-checked at send time: the note still exists, isn't seen, kept,
 *   dismissed or hidden; the recipient still has the flag and alerts on.
 * - Given up after an hour: a late alert is pointless.
 */
final class NoteDrainer
{
    public const TITLE = 'Offing';

    public const GIVE_UP_MINUTES = 60;

    public const QUIET_MINUTES = 10;

    public function __construct(private ?PushSender $push = null) {}

    /**
     * @return array{sent: int, skipped: int, failed: int, retrying: int}
     */
    public function drain(CarbonImmutable $now, int $limit = 200): array
    {
        $totals = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'retrying' => 0];

        $pending = OutboxMessage::query()
            ->where('kind', OutboxMessage::KIND_NOTE)
            ->where('status', OutboxMessage::PENDING)
            ->where('send_at', '<=', $now)
            ->orderBy('send_at')
            ->limit($limit)
            ->get();

        $copies = NoteRecipient::query()
            ->with('note:id,sender_user_id')
            ->whereIn('id', $pending->map(fn (OutboxMessage $m) => $m->noteRecipientId() ?? 0))
            ->get()
            ->keyBy('id');

        // One alert per recipient + sender.
        $groups = $pending->groupBy(function (OutboxMessage $m) use ($copies) {
            $copy = $copies->get($m->noteRecipientId() ?? 0);

            return $m->user_id.':'.($copy?->note->sender_user_id ?? 'gone-'.$m->id);
        });

        foreach ($groups as $messages) {
            $outcome = $this->sendGroup($messages, $copies, $now);
            $totals[$outcome] += $messages->count();
        }

        return $totals;
    }

    /**
     * @param  Collection<int, OutboxMessage>  $messages  same recipient, same sender
     * @param  Collection<int, NoteRecipient>  $copies
     * @return 'sent'|'skipped'
     */
    private function sendGroup(Collection $messages, Collection $copies, CarbonImmutable $now): string
    {
        /** @var OutboxMessage $first */
        $first = $messages->first();
        $live = $messages->map(fn (OutboxMessage $m) => $copies->get($m->noteRecipientId() ?? 0))->filter();

        if ($live->isEmpty()) {
            return $this->skip($messages, 'The note was deleted before sending.');
        }

        if ($messages->every(fn (OutboxMessage $m) => $m->send_at->addMinutes(self::GIVE_UP_MINUTES)->isBefore($now))) {
            return $this->skip($messages, 'Too late to be useful (cron was down?).');
        }

        $user = User::find($first->user_id);

        if ($user === null || ! $user->note_alerts || ! Feature::for($user)->active(Notes::class)) {
            return $this->skip($messages, 'Note alerts were turned off before sending.');
        }

        $senderId = (int) $live->first()->note->sender_user_id;
        $sender = User::find($senderId);

        if ($sender === null) {
            return $this->skip($messages, 'The sender’s account was deleted.');
        }

        // Still worth saying? Only notes they haven't seen, kept or dismissed.
        $unseen = $user->receivedNotes()->fresh()->whereNull('seen_at')
            ->whereHas('note', fn ($q) => $q->where('sender_user_id', $senderId))
            ->count();

        if ($unseen === 0) {
            return $this->skip($messages, 'Already seen in the app.');
        }

        if ($this->alertedRecently($user, $senderId, $now)) {
            return $this->skip($messages, 'Folded into an alert sent a few minutes ago.');
        }

        $status = $this->push()->status();
        $devices = $status->ready ? $user->devices()->get() : collect();

        if ($devices->isEmpty()) {
            return $this->skip($messages, $status->ready || ! $status->configured ? 'No device to notify (no email for notes).' : "Push unavailable: {$status->reason}");
        }

        try {
            $result = $this->push()->send($devices, self::payload($sender, $unseen));
        } catch (Throwable $e) {
            report($e);

            return $this->skip($messages, 'Push failed: '.class_basename($e));
        }

        if ($result->accepted === 0) {
            return $this->skip($messages, 'Push failed: '.($result->errors[0] ?? 'every device’s subscription had expired'));
        }

        foreach ($messages as $message) {
            $message->update(['status' => OutboxMessage::SENT, 'sent_at' => $now, 'delivered_via' => 'push', 'attempts' => $message->attempts + 1]);
        }

        return 'sent';
    }

    /**
     * The words on the lock screen: who, never what.
     *
     * @return array{title: string, body: string, url: string, tag: string}
     */
    public static function payload(User $sender, int $count): array
    {
        $name = Str::before(trim($sender->name), ' ') ?: 'Someone';

        return [
            'title' => self::TITLE,
            'body' => $count > 1 ? "{$name} left you {$count} notes." : "{$name} left you a note.",
            'url' => route('notes.index', [], false),
            // Same tag → a newer alert from Sam replaces the last one.
            'tag' => "notes-from-{$sender->id}",
        ];
    }

    private function alertedRecently(User $user, int $senderId, CarbonImmutable $now): bool
    {
        $ids = OutboxMessage::query()
            ->where('kind', OutboxMessage::KIND_NOTE)
            ->where('user_id', $user->id)
            ->where('status', OutboxMessage::SENT)
            ->where('sent_at', '>=', $now->subMinutes(self::QUIET_MINUTES))
            ->get()
            ->map(fn (OutboxMessage $m) => $m->noteRecipientId() ?? 0);

        return $ids->isNotEmpty() && NoteRecipient::query()->whereIn('id', $ids)
            ->whereHas('note', fn ($q) => $q->where('sender_user_id', $senderId))
            ->exists();
    }

    /**
     * @param  Collection<int, OutboxMessage>  $messages
     * @return 'skipped'
     */
    private function skip(Collection $messages, string $reason): string
    {
        foreach ($messages as $message) {
            $message->update(['status' => OutboxMessage::SKIPPED, 'last_error' => Str::limit($reason, 1000)]);
        }

        return 'skipped';
    }

    private function push(): PushSender
    {
        return $this->push ??= app(PushSender::class);
    }
}
