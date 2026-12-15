<?php

namespace App\Support\Notes;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Quiet mutes (spec §27): "stop showing notes from Sam". Sam isn't told and
 * nothing changes for them; their notes arrive hidden and are purged.
 */
final class Mutes
{
    public static function has(User $user, int $mutedUserId): bool
    {
        return DB::table('note_mutes')->where('user_id', $user->id)->where('muted_user_id', $mutedUserId)->exists();
    }

    /**
     * Of these recipients, the ids that have muted the sender.
     *
     * @param  list<int>  $recipientIds
     * @return array<int, int>
     */
    public static function mutedBy(int $senderId, array $recipientIds): array
    {
        return DB::table('note_mutes')->where('muted_user_id', $senderId)->whereIn('user_id', $recipientIds)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public static function list(User $user): array
    {
        return DB::table('note_mutes')
            ->join('users', 'users.id', '=', 'note_mutes.muted_user_id')
            ->where('note_mutes.user_id', $user->id)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }

    /** @return bool whether anything changed */
    public static function mute(User $user, int $mutedUserId): bool
    {
        return DB::table('note_mutes')->insertOrIgnore(['user_id' => $user->id, 'muted_user_id' => $mutedUserId, 'created_at' => now()]) > 0;
    }

    /** @return bool whether anything changed */
    public static function unmute(User $user, int $mutedUserId): bool
    {
        return DB::table('note_mutes')->where('user_id', $user->id)->where('muted_user_id', $mutedUserId)->delete() > 0;
    }
}
