<?php

namespace App\Support\Notes;

use App\Features\Notes;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Pennant\Feature;

/**
 * Who you can leave a note for (spec §27): anyone with an account aboard a
 * crew with you, who has Notes too (otherwise the note would vanish). Not
 * passengers — they have no account — and never yourself, because a note
 * to yourself is a to-do (spec §1). Checked when a note is sent, never
 * afterwards.
 */
final class Crewmates
{
    /**
     * @return Collection<int, User> keyed by user id, sorted by name
     */
    public static function for(User $sender): Collection
    {
        return User::query()
            ->whereKeyNot($sender->id)
            ->whereIn('id', CrewMember::query()->active()->whereNotNull('user_id')->whereIn('crew_id', self::crewIds($sender))->select('user_id'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->filter(fn (User $user) => Feature::for($user)->active(Notes::class))
            ->keyBy('id');
    }

    /**
     * Your crews with the note-able crewmates in each, for the "Everyone in
     * Home" shortcut. Crews where nobody else can get a note are left out.
     *
     * @param  Collection<int, User>  $crewmates  from for()
     * @return array<int, array{id: int, name: string, members: array<int, int>}>
     */
    public static function crews(User $sender, Collection $crewmates): array
    {
        return Crew::query()
            ->whereIn('id', self::crewIds($sender))
            ->with(['activeMembers' => fn ($q) => $q->whereNotNull('user_id')])
            ->orderBy('name')
            ->get()
            ->map(fn (Crew $crew) => [
                'id' => $crew->id,
                'name' => $crew->name,
                'members' => $crew->activeMembers->map(fn (CrewMember $m) => (int) $m->user_id)->filter(fn (int $id) => $crewmates->has($id))->values()->all(),
            ])
            ->filter(fn (array $crew) => $crew['members'] !== [])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, int>
     */
    private static function crewIds(User $user): Collection
    {
        return CrewMember::query()->active()->where('user_id', $user->id)->whereHas('crew')->pluck('crew_id');
    }
}
