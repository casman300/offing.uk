<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One recipient's own copy of a note (spec §27): they keep it, dismiss it
 * or ♥ it without touching anyone else's copy. `hidden_at` is set when the
 * note arrived from someone they'd muted — stored, never shown, purged.
 *
 * @property int $id
 * @property int $note_id
 * @property int $recipient_user_id
 * @property ?Carbon $seen_at
 * @property ?Carbon $kept_at
 * @property ?Carbon $dismissed_at
 * @property ?Carbon $hidden_at
 * @property ?string $reaction
 * @property ?Carbon $created_at
 */
class NoteRecipient extends Model
{
    public const UPDATED_AT = null;

    public const HEART = 'heart';

    protected $fillable = ['note_id', 'recipient_user_id', 'seen_at', 'kept_at', 'dismissed_at', 'hidden_at', 'reaction'];

    protected function casts(): array
    {
        return [
            'seen_at' => 'datetime',
            'kept_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Note, $this>
     */
    public function note(): BelongsTo
    {
        return $this->belongsTo(Note::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    /**
     * Copies the recipient can see: not from a muted sender.
     *
     * @param  Builder<NoteRecipient>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->whereNull('hidden_at');
    }

    /**
     * Visible and neither kept nor dismissed: the Dashboard's "new" pile.
     *
     * @param  Builder<NoteRecipient>  $query
     */
    public function scopeFresh(Builder $query): void
    {
        $query->whereNull('hidden_at')->whereNull('kept_at')->whereNull('dismissed_at');
    }
}
