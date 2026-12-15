<?php

namespace App\Support\Notes;

use App\Models\AuditLog;
use App\Models\Note;
use App\Models\NoteRecipient;
use App\Models\OutboxMessage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leaves a note (spec §27): one note row, one copy per recipient, one
 * content-free alert per recipient in the outbox, and an audit row that
 * records who and what kind — never what it says.
 *
 * Recipients who've muted the sender get a hidden copy and no alert, so
 * nothing about sending looks different to the sender.
 */
final class SendNote
{
    /**
     * @param  list<int>  $recipientIds  already checked against Crewmates::for()
     *
     * @throws ValidationException when a rate limit is hit
     */
    public static function send(User $sender, array $recipientIds, ?Sketch $sketch, ?string $body, ?string $altText, string $paper, ?string $ip = null): Note
    {
        self::throttle($sender, $recipientIds);

        $muted = Mutes::mutedBy($sender->id, $recipientIds);

        $note = DB::transaction(function () use ($sender, $recipientIds, $sketch, $body, $altText, $paper, $muted) {
            $now = now();

            $note = Note::create([
                'sender_user_id' => $sender->id,
                'sketch' => $sketch?->toJson(),
                'body' => $body,
                'alt_text' => $sketch !== null ? $altText : null,
                'paper' => $paper,
                'via' => Note::VIA_APP,
            ]);

            foreach ($recipientIds as $id) {
                $hidden = in_array($id, $muted, true);

                $copy = $note->recipients()->create([
                    'recipient_user_id' => $id,
                    'hidden_at' => $hidden ? $now : null,
                ]);

                if (! $hidden) {
                    self::queueAlert($copy, $now);
                }
            }

            return $note;
        });

        AuditLog::record($sender, 'note.sent', $note, [
            'recipients' => $recipientIds,
            'has_sketch' => $sketch !== null,
            'has_body' => $body !== null,
            'via' => Note::VIA_APP,
        ], $ip);

        return $note;
    }

    private static function queueAlert(NoteRecipient $copy, Carbon $now): void
    {
        OutboxMessage::query()->insert([
            'user_id' => $copy->recipient_user_id,
            'kind' => OutboxMessage::KIND_NOTE,
            'channel' => 'push',
            'dedupe_key' => "note:{$copy->id}",
            'payload' => json_encode(['note_recipient_id' => $copy->id]),
            'send_at' => $now,
            'status' => OutboxMessage::PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Generous for affection, a limit on floods: 30 notes a day from one
     * person, and 10 an hour to any one recipient.
     *
     * @param  list<int>  $recipientIds
     */
    private static function throttle(User $sender, array $recipientIds): void
    {
        $today = $sender->sentNotes()->where('created_at', '>=', now()->subDay())->count();

        if ($today >= Note::DAILY_LIMIT) {
            throw ValidationException::withMessages(['recipients' => 'That’s a lot of notes for one day. The bottle will be ready again tomorrow.']);
        }

        $busy = NoteRecipient::query()
            ->whereIn('recipient_user_id', $recipientIds)
            ->where('created_at', '>=', now()->subHour())
            ->whereHas('note', fn ($q) => $q->where('sender_user_id', $sender->id))
            ->selectRaw('recipient_user_id, count(*) as total')
            ->groupBy('recipient_user_id')
            ->havingRaw('count(*) >= ?', [Note::HOURLY_PER_RECIPIENT])
            ->exists();

        if ($busy) {
            throw ValidationException::withMessages(['recipients' => 'You’ve left a lot of notes for them this hour. Give it a little while.']);
        }
    }
}
