<?php

namespace App\Support\Notes;

use App\Models\Note;
use App\Models\NoteRecipient;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Notes as the pages see them (spec §27). A received note is the viewer's
 * own copy (its id is the copy's id); a sent note shows who it went to and
 * any ♥ — never whether it's been seen (no read receipts).
 */
final class NoteView
{
    /**
     * @param  Collection<int, NoteRecipient>  $copies  with note.sender and note.recipients.recipient loaded
     * @return array<int, array<string, mixed>>
     */
    public static function received(Collection $copies, User $viewer): array
    {
        return $copies->map(fn (NoteRecipient $copy) => [
            'id' => $copy->id,
            'from' => ['id' => $copy->note->sender_user_id, 'name' => $copy->note->sender->name ?? 'A former crewmate'],
            'others' => $copy->note->recipients
                ->filter(fn (NoteRecipient $other) => $other->recipient_user_id !== $viewer->id && $other->recipient !== null)
                ->map(fn (NoteRecipient $other) => self::firstName($other->recipient->name))
                ->values()->all(),
            ...self::content($copy->note),
            'kept' => $copy->kept_at !== null,
            'dismissedAt' => $copy->dismissed_at?->toIso8601String(),
            'hearted' => $copy->reaction === NoteRecipient::HEART,
            'createdAt' => $copy->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, Note>  $notes  with recipients.recipient loaded
     * @return array<int, array<string, mixed>>
     */
    public static function sent(Collection $notes): array
    {
        return $notes->map(fn (Note $note) => [
            'id' => $note->id,
            'to' => $note->recipients->map(fn (NoteRecipient $copy) => [
                'name' => $copy->recipient->name ?? 'A former crewmate',
                // A muted recipient's ♥ can't exist, and their copy looks like anyone else's.
                'hearted' => $copy->reaction === NoteRecipient::HEART,
            ])->values()->all(),
            ...self::content($note),
            'createdAt' => $note->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @return array{paper: string, sketch: ?string, body: ?string, altText: ?string, via: string}
     */
    private static function content(Note $note): array
    {
        return [
            'paper' => $note->paper,
            'sketch' => $note->sketch,
            'body' => $note->body,
            'altText' => $note->alt_text,
            'via' => $note->via,
        ];
    }

    public static function firstName(string $name): string
    {
        return Str::before(trim($name), ' ') ?: $name;
    }
}
