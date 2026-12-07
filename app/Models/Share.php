<?php

namespace App\Models;

use App\Features\Calendar as CalendarFeature;
use App\Features\Sharing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Laravel\Pennant\Feature;

/**
 * A personal calendar share (spec §7): one-way, from the grantor to the
 * grantee — "how much of *my* calendar can you see?". Separate from crews
 * (what *we* own together): joining a crew never shares a calendar, and a
 * share never puts anyone aboard a crew.
 *
 * Offered, then only in force once the grantee accepts (§22). Either side
 * can end it: the grantee declines or leaves, the grantor revokes.
 *
 * A share covers the grantor's own calendars — not crew calendars (the crew
 * decides who sees those) and not their subscriptions (someone else's feed
 * isn't theirs to pass on). What each level sees is decided in sees().
 * Shared calendars are read-only, whatever the level, for now.
 */
class Share extends Model
{
    public const PARTNER = 'partner';

    public const FULL_READ = 'full_read';

    public const TAGGED_ONLY = 'tagged_only';

    public const LEVELS = [self::PARTNER, self::FULL_READ, self::TAGGED_ONLY];

    /** Waiting for the grantee to answer. */
    public const OFFERED = 'offered';

    /** In force. */
    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    /** Ended by the grantor — including withdrawing an offer. */
    public const REVOKED = 'revoked';

    /** Ended by the grantee. */
    public const LEFT = 'left';

    /** Ended because the grantee accepted a newer share from the same grantor. */
    public const REPLACED = 'replaced';

    /** What the grantee sees of one event. */
    public const SEES_DETAILS = 'details';

    public const SEES_BUSY = 'busy';

    protected $fillable = [
        'grantee_email',
        'level',
    ];

    protected function casts(): array
    {
        return [
            'accepted_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grantor_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function grantee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grantee_user_id');
    }

    /**
     * The grantor's own entry for the grantee, linked when they accept.
     *
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public static function levelLabel(string $level): string
    {
        return match ($level) {
            self::PARTNER => 'Partner',
            self::FULL_READ => 'Full read',
            self::TAGGED_ONLY => 'Tagged only',
            default => $level,
        };
    }

    /** Offered or accepted — not yet ended. */
    public function isLive(): bool
    {
        return in_array($this->status, [self::OFFERED, self::ACCEPTED], true);
    }

    /**
     * @param  Builder<Share>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', [self::OFFERED, self::ACCEPTED]);
    }

    /**
     * Offers waiting for this user's answer: made to their account, or to
     * their address before it had one.
     *
     * @param  Builder<Share>  $query
     */
    public function scopeOfferedTo(Builder $query, User $user): void
    {
        $query->where('status', self::OFFERED)->where(fn ($q) => $q
            ->where('grantee_user_id', $user->id)
            ->orWhere(fn ($q) => $q->whereNull('grantee_user_id')->where('grantee_email', self::normaliseEmail((string) $user->email))));
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * The shares in force *to* this user, keyed by grantor id — empty unless
     * they have the flags, so switching `sharing` off hides every shared
     * calendar at once.
     *
     * @return Collection<int, Share>
     */
    public static function receivedBy(User $user): Collection
    {
        if (! Feature::for($user)->allAreActive([CalendarFeature::class, Sharing::class])) {
            return collect();
        }

        return self::query()
            ->where('grantee_user_id', $user->id)
            ->where('status', self::ACCEPTED)
            ->with('grantor:id,name')
            ->get()
            ->keyBy('grantor_user_id');
    }

    /**
     * What the grantee sees of one of the grantor's events (§7): its
     * details, a detail-free "Busy" block, or nothing (null).
     *
     * `private` and busy/free are independent flags. Only a Partner sees
     * anything of a private event — a "Busy" block when it's busy, nothing
     * when it's free. Full read sees every other event; Tagged only sees
     * just the ones tagging a person linked to the grantee's account.
     */
    public function sees(Event $event): ?string
    {
        if ($event->isPrivate()) {
            return $this->level === self::PARTNER && $event->transparency !== Event::FREE ? self::SEES_BUSY : null;
        }

        if ($this->level === self::TAGGED_ONLY) {
            return $event->isTaggedFor((int) $this->grantee_user_id) ? self::SEES_DETAILS : null;
        }

        return self::SEES_DETAILS;
    }
}
