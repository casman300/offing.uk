<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A handwritten post-it note (spec §27): a drawing and/or a few typed words
 * on coloured paper, left for one or more crewmates. Never edited after
 * sending, and deliberately has no due date or done state — a note is a
 * message, not a reminder (spec §1).
 *
 * `sketch` holds canonical stroke JSON (App\Support\Notes\Sketch), never
 * what the browser sent. Sketch, body and alt text are encrypted at rest.
 *
 * @property int $id
 * @property int $sender_user_id
 * @property ?string $sketch
 * @property ?string $body
 * @property ?string $alt_text
 * @property string $paper
 * @property string $via
 */
class Note extends Model
{
    public const UPDATED_AT = null;

    public const PAPERS = ['lemon', 'rose', 'sky', 'mint', 'peach'];

    public const MAX_BODY = 280;

    public const MAX_ALT = 200;

    public const MAX_RECIPIENTS = 10;

    /** Notes one person can send in a day, and to one recipient in an hour. */
    public const DAILY_LIMIT = 30;

    public const HOURLY_PER_RECIPIENT = 10;

    /** Dismissed and hidden copies are purged after this many days. */
    public const PURGE_AFTER_DAYS = 30;

    public const VIA_APP = 'app';

    protected $fillable = ['sender_user_id', 'sketch', 'body', 'alt_text', 'paper', 'via'];

    protected function casts(): array
    {
        return [
            'sketch' => 'encrypted',
            'body' => 'encrypted',
            'alt_text' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    /**
     * @return HasMany<NoteRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(NoteRecipient::class);
    }
}
