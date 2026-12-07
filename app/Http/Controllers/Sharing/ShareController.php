<?php

namespace App\Http\Controllers\Sharing;

use App\Http\Controllers\Controller;
use App\Mail\ShareOfferedMail;
use App\Models\AuditLog;
use App\Models\CrewMember;
use App\Models\Person;
use App\Models\Share;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Personal calendar shares (spec §7, §22): one-way, offered by the owner
 * and in force only once the recipient accepts. The recipient can decline
 * or leave; the owner can revoke (or withdraw an offer). Every step is
 * audited.
 *
 * No Offing-wide search (§7): you offer to an email address, or pick a
 * crewmate. The owner sees the same thing whether or not the address has an
 * account — an offer to one without waits for it — and sees the address,
 * not the account's name, until the offer is accepted.
 */
class ShareController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $given = Share::query()->where('grantor_user_id', $user->id)->live()->with(['grantee:id,name', 'person:id,name'])->latest('id')->get();
        $received = Share::query()
            ->where(fn ($q) => $q->offeredTo($user)->orWhere(fn ($q) => $q->where('grantee_user_id', $user->id)->where('status', Share::ACCEPTED)))
            ->with('grantor:id,name')
            ->latest('id')
            ->get();

        $sharingWith = $given->pluck('grantee_user_id')->filter()->all();

        return Inertia::render('calendar/sharing', [
            'levels' => collect(Share::LEVELS)->map(fn (string $level) => ['value' => $level, 'label' => Share::levelLabel($level)])->values(),
            'given' => $given->map(fn (Share $share) => [
                'id' => $share->id,
                // The address until they accept: an offer mustn't reveal whose account it is.
                'to' => $share->status === Share::ACCEPTED ? (string) $share->grantee?->name : $share->grantee_email,
                'level' => $share->level,
                'status' => $share->status,
                'person' => $share->person?->name,
                'since' => ($share->accepted_at ?? $share->created_at)?->toDateString(),
            ])->values(),
            'received' => $received->map(fn (Share $share) => [
                'id' => $share->id,
                'from' => (string) $share->grantor?->name,
                'level' => $share->level,
                'status' => $share->status,
                'since' => ($share->accepted_at ?? $share->created_at)?->toDateString(),
            ])->values(),
            'crewmates' => $this->crewmates($user)
                ->reject(fn (User $mate) => in_array($mate->id, $sharingWith, true))
                ->map(fn (User $mate) => ['id' => $mate->id, 'name' => $mate->name])
                ->values(),
            // Your own People, to say which one is them — accepting links it.
            'people' => $user->people()->whereNull('linked_user_id')->orderBy('name')->get(['id', 'name'])
                ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['nullable', 'required_without:user_id', 'email:rfc', 'max:255'],
            'user_id' => ['nullable', 'integer'],
            'level' => ['required', Rule::in(Share::LEVELS)],
            'person_id' => ['nullable', 'integer'],
        ], [
            'email.required_without' => 'Who would you like to share with?',
        ]);

        if (! empty($data['user_id'])) {
            // A crewmate quick pick: only people you're already aboard with.
            $grantee = $this->crewmates($user)->firstWhere('id', (int) $data['user_id']);
            if ($grantee === null) {
                throw ValidationException::withMessages(['email' => 'Pick one of your crewmates, or type an email address.']);
            }
            $email = Share::normaliseEmail((string) $grantee->email);
        } else {
            $email = Share::normaliseEmail((string) $data['email']);
            $grantee = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        }

        if ($grantee?->id === $user->id || $email === Share::normaliseEmail((string) $user->email)) {
            throw ValidationException::withMessages(['email' => 'That’s you — you already see your own calendar.']);
        }

        $person = null;
        if (! empty($data['person_id'])) {
            $person = $user->people()->whereNull('linked_user_id')->find((int) $data['person_id']);
            if ($person === null) {
                throw ValidationException::withMessages(['person_id' => 'Pick someone from your People.']);
            }
        }

        $already = Share::query()->where('grantor_user_id', $user->id)->live()
            ->where(fn ($q) => $q->where('grantee_email', $email)->when($grantee !== null, fn ($q) => $q->orWhere('grantee_user_id', $grantee?->id)))
            ->exists();
        if ($already) {
            throw ValidationException::withMessages(['email' => 'You’re already sharing with them (or waiting for an answer). Stop that share first to change its level.']);
        }

        $share = new Share(['grantee_email' => $email, 'level' => $data['level']]);
        $share->grantor()->associate($user);
        $share->grantee()->associate($grantee);
        $share->person()->associate($person);
        $share->status = Share::OFFERED;
        $share->save();

        AuditLog::record($user, 'share.offered', $share, [
            'level' => $share->level,
            'via' => empty($data['user_id']) ? 'email' : 'crewmate',
            'person_id' => $person?->id,
        ], $request->ip());

        // Only an account can answer, so only an account is emailed. The
        // owner is told the same either way.
        if ($grantee !== null) {
            Mail::to($grantee->email)->queue(new ShareOfferedMail($user->name, Share::levelLabel($share->level), route('calendar.sharing.index')));
        }

        return back()->with('status', "Offered to {$email}. Nothing is shared until they accept.");
    }

    public function accept(Request $request, int $share): RedirectResponse
    {
        $user = $request->user();
        $model = Share::query()->offeredTo($user)->findOrFail($share);

        $accepted = DB::transaction(function () use ($model, $user, $request) {
            // An atomic claim, so a double-click (or a race with a revoke) answers once.
            $claimed = Share::query()->whereKey($model->id)->where('status', Share::OFFERED)
                ->update(['status' => Share::ACCEPTED, 'grantee_user_id' => $user->id, 'accepted_at' => now(), 'updated_at' => now()]);

            if ($claimed === 0) {
                return false;
            }

            // One share in force per pair: a newer one replaces any other.
            Share::query()->whereKeyNot($model->id)->live()
                ->where('grantor_user_id', $model->grantor_user_id)
                ->where(fn ($q) => $q->where('grantee_user_id', $user->id)->orWhere(fn ($q) => $q->whereNull('grantee_user_id')->where('grantee_email', $model->grantee_email)))
                ->get()
                ->each(function (Share $old) use ($user, $model, $request) {
                    $old->forceFill(['status' => Share::REPLACED, 'ended_at' => now()])->save();
                    AuditLog::record($user, 'share.replaced', $old, ['by_share_id' => $model->id], $request->ip());
                });

            // Their entry in the owner's People now links to them (consent, §6).
            $linked = $model->person_id !== null && Person::query()
                ->whereKey($model->person_id)
                ->where('owner_type', (new User)->getMorphClass())
                ->where('owner_id', $model->grantor_user_id)
                ->whereNull('linked_user_id')
                ->update(['linked_user_id' => $user->id]) > 0;

            AuditLog::record($user, 'share.accepted', $model, ['level' => $model->level, 'linked_person_id' => $linked ? $model->person_id : null], $request->ip());

            return true;
        });

        abort_unless($accepted, 404);

        return back()->with('status', 'You can now see '.self::whose($model).' calendar ('.Share::levelLabel($model->level).').');
    }

    public function decline(Request $request, int $share): RedirectResponse
    {
        $user = $request->user();
        $model = Share::query()->offeredTo($user)->findOrFail($share);

        $this->end($model, Share::DECLINED, $user, $request, ['grantee_user_id' => $user->id]);

        return back()->with('status', 'Declined. Nothing was shared.');
    }

    /** The recipient stops seeing a calendar shared with them. */
    public function leave(Request $request, int $share): RedirectResponse
    {
        $user = $request->user();
        $model = Share::query()->where('grantee_user_id', $user->id)->where('status', Share::ACCEPTED)->findOrFail($share);

        $this->end($model, Share::LEFT, $user, $request);

        return back()->with('status', 'You no longer see '.self::whose($model).' calendar.');
    }

    /** The owner stops a share, or withdraws an offer. */
    public function revoke(Request $request, int $share): RedirectResponse
    {
        $user = $request->user();
        $model = Share::query()->where('grantor_user_id', $user->id)->live()->findOrFail($share);
        $wasOffer = $model->status === Share::OFFERED;

        $this->end($model, Share::REVOKED, $user, $request);

        return back()->with('status', $wasOffer ? 'Withdrew the offer.' : 'Stopped sharing. They no longer see your calendar.');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function end(Share $share, string $status, User $user, Request $request, array $extra = []): void
    {
        $from = $share->status;
        $ended = Share::query()->whereKey($share->id)->where('status', $from)
            ->update(['status' => $status, 'ended_at' => now(), 'updated_at' => now()] + $extra);

        abort_if($ended === 0, 404);

        AuditLog::record($user, 'share.'.$status, $share, ['level' => $share->level, 'was' => $from], $request->ip());
    }

    /** "Charlie’s" — or "their" if the name's missing. */
    private static function whose(Share $share): string
    {
        $name = $share->grantor?->name;

        return filled($name) ? "{$name}’s" : 'their';
    }

    /**
     * Accounts aboard a crew with this user — the quick picks.
     *
     * @return Collection<int, User>
     */
    private function crewmates(User $user): Collection
    {
        $crewIds = $user->crewMemberships()->whereHas('crew')->pluck('crew_id');

        $ids = CrewMember::query()->active()->whereIn('crew_id', $crewIds)->whereNotNull('user_id')->where('user_id', '!=', $user->id)->pluck('user_id');

        return User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'email']);
    }
}
