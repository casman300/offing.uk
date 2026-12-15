<?php

namespace App\Support\Notes;

use App\Models\Note;
use App\Models\NoteRecipient;
use Carbon\CarbonImmutable;

/**
 * Notes retention (spec §27): dismissed copies can be restored for 30 days,
 * hidden ones (from a muted sender) are never shown; both are then deleted
 * for good. A note goes once nobody has a copy left. Kept and new notes stay
 * until someone deletes them.
 */
final class Retention
{
    /**
     * @return array{copies: int, notes: int}
     */
    public static function prune(CarbonImmutable $now): array
    {
        $cutoff = $now->subDays(Note::PURGE_AFTER_DAYS);

        $copies = NoteRecipient::query()
            ->where(fn ($q) => $q->where('dismissed_at', '<', $cutoff)->orWhere('hidden_at', '<', $cutoff))
            ->delete();

        $notes = Note::query()->whereDoesntHave('recipients')->delete();

        return ['copies' => (int) $copies, 'notes' => (int) $notes];
    }
}
