<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * A calendar (spec §6/§7) — the sharing unit for events. Owned by a user
 * (just them) or a crew (every crewmate). Events inherit its visibility;
 * nothing is shared per event.
 *
 * A calendar with `feed_subscription_id` holds a subscribed external feed
 * (spec §13): owned by the subscriber alone, read-only, renamed and
 * removed from Settings → Subscriptions rather than here.
 */
class Calendar extends Model
{
    use SoftDeletes;

    /** §7: who can edit — everyone aboard, or captains only. */
    public const EDITORS_CREW = 'crew';

    public const EDITORS_CAPTAINS = 'captains';

    /** The palette a calendar's colour is picked from (Tailwind 600s — readable with white text). */
    public const COLOURS = ['#2563eb', '#0d9488', '#16a34a', '#ca8a04', '#ea580c', '#dc2626', '#db2777', '#7c3aed', '#475569'];

    protected $fillable = [
        'name',
        'colour',
        'editors',
        'created_by_user_id',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * @return BelongsTo<FeedSubscription, $this>
     */
    public function feedSubscription(): BelongsTo
    {
        return $this->belongsTo(FeedSubscription::class);
    }

    /** Holds a subscribed feed's events: nobody edits them here, the source does. */
    public function isFeed(): bool
    {
        return $this->feed_subscription_id !== null;
    }

    public function isCrewCalendar(): bool
    {
        return $this->owner_type === (new Crew)->getMorphClass();
    }

    /**
     * Calendars owned by the user, or by a crew they're aboard — and, with
     * `$withShared`, the calendars shared with them (§7). Shared calendars
     * are opt-in so nothing that publishes "your" calendar onwards (the
     * outbound feed, AI connections) picks up someone else's by accident.
     *
     * @param  Builder<Calendar>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user, bool $withShared = false): void
    {
        $crewIds = $user->crewMemberships()->active()->whereHas('crew')->pluck('crew_id');
        $grantorIds = $withShared ? Share::receivedBy($user)->keys()->all() : [];

        $query->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('owner_type', $user->getMorphClass())->where('owner_id', $user->id))
            ->orWhere(fn ($q) => $q->where('owner_type', (new Crew)->getMorphClass())->whereIn('owner_id', $crewIds))
            ->when($grantorIds !== [], fn ($q) => $q->orWhere(fn ($q) => $q
                ->where('owner_type', $user->getMorphClass())
                ->whereIn('owner_id', $grantorIds)
                ->whereNull('feed_subscription_id'))));
    }

    /**
     * The share this calendar reaches the viewer through: someone else's own
     * calendar (not a crew's, not a subscription) whose owner shares with
     * them. Null for their own and crew calendars, and for anything not
     * shared with them. Pass Share::receivedBy() when asking about several
     * calendars, to look it up once.
     *
     * @param  Collection<int, Share>|null  $received
     */
    public function sharedWith(User $user, ?Collection $received = null): ?Share
    {
        if ($this->isCrewCalendar() || $this->isFeed() || (int) $this->owner_id === $user->id) {
            return null;
        }

        return ($received ?? Share::receivedBy($user))->get((int) $this->owner_id);
    }

    /**
     * Who can be tagged on its events: a crew calendar's own people, or for
     * a personal calendar its owner's People and the people of every crew
     * they're aboard. Never another user's private People.
     *
     * @return Builder<Person>
     */
    public function taggablePeople(): Builder
    {
        $crew = (new Crew)->getMorphClass();

        if ($this->isCrewCalendar()) {
            return Person::query()->where('owner_type', $crew)->where('owner_id', $this->owner_id);
        }

        $owner = User::query()->find($this->owner_id);
        $crewIds = $owner === null ? [] : $owner->crewMemberships()->whereHas('crew')->pluck('crew_id')->all();

        return Person::query()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('owner_type', (new User)->getMorphClass())->where('owner_id', $this->owner_id))
            ->orWhere(fn ($q) => $q->where('owner_type', $crew)->whereIn('owner_id', $crewIds)));
    }

    /**
     * The viewer's membership of the owning crew; null for a private
     * calendar or someone not aboard.
     */
    public function membershipOf(User $user): ?CrewMember
    {
        if (! $this->isCrewCalendar()) {
            return null;
        }

        return CrewMember::query()->active()->where('crew_id', $this->owner_id)->where('user_id', $user->id)->first();
    }

    public function viewableBy(User $user): bool
    {
        if ($this->isCrewCalendar()) {
            return $this->membershipOf($user) !== null;
        }

        return (int) $this->owner_id === $user->id || $this->sharedWith($user) !== null;
    }

    public function editableBy(User $user): bool
    {
        if ($this->isFeed()) {
            return false;
        }

        if (! $this->isCrewCalendar()) {
            return (int) $this->owner_id === $user->id;
        }

        $me = $this->membershipOf($user);

        return $me !== null && ($this->editors === self::EDITORS_CREW || $me->isCaptain());
    }

    /** Renaming, recolouring, the edit switch and deleting: captains only on a crew calendar. */
    public function manageableBy(User $user): bool
    {
        if ($this->isFeed()) {
            return false;
        }

        if (! $this->isCrewCalendar()) {
            return (int) $this->owner_id === $user->id;
        }

        return (bool) $this->membershipOf($user)?->isCaptain();
    }

    public function ownerLabel(): string
    {
        if ($this->isFeed()) {
            return 'Subscribed';
        }

        return $this->isCrewCalendar() ? ($this->owner->name ?? 'Crew') : 'Just me';
    }

    /**
     * The user's calendars, making their first one on the way in — everyone
     * has somewhere to put an event without a setup step.
     */
    public static function ensurePersonal(User $user): self
    {
        $existing = self::query()
            ->where('owner_type', $user->getMorphClass())
            ->where('owner_id', $user->id)
            ->whereNull('feed_subscription_id')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $calendar = self::make(['name' => 'My calendar', 'colour' => self::COLOURS[0], 'created_by_user_id' => $user->id]);
        $calendar->owner()->associate($user)->save();

        return $calendar;
    }
}
