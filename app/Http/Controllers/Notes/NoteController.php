<?php

namespace App\Http\Controllers\Notes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Note;
use App\Models\NoteRecipient;
use App\Models\User;
use App\Support\Notes\Crewmates;
use App\Support\Notes\Mutes;
use App\Support\Notes\NoteView;
use App\Support\Notes\SendNote;
use App\Support\Notes\Sketch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Notes (spec §27): handwritten post-it notes between crewmates.
 *
 * Received notes are always looked up through the viewer's own copy and
 * sent notes through the viewer's own sender id, so any other id is a 404 —
 * never a 403 that would confirm it exists.
 */
class NoteController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $copies = $user->receivedNotes()->visible()
            ->where(fn ($q) => $q->whereNull('dismissed_at')->orWhere('dismissed_at', '>=', now()->subDays(Note::PURGE_AFTER_DAYS)))
            ->with(['note.sender:id,name', 'note.recipients.recipient:id,name'])
            ->latest('id')
            ->get();

        $sent = $user->sentNotes()->with('recipients.recipient:id,name')->latest('id')->limit(100)->get();

        $props = [
            'received' => NoteView::received($copies, $user),
            'sent' => NoteView::sent($sent),
            'alerts' => $user->note_alerts,
            'muted' => Mutes::list($user),
            'canSend' => Crewmates::for($user)->isNotEmpty(),
        ];

        self::markSeen($user);

        return Inertia::render('notes/index', $props);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        $crewmates = Crewmates::for($user);
        $to = (int) $request->query('to');

        return Inertia::render('notes/create', [
            'crewmates' => $crewmates->map(fn (User $mate) => ['id' => $mate->id, 'name' => $mate->name])->values(),
            'crews' => Crewmates::crews($user, $crewmates),
            'to' => $crewmates->has($to) ? [$to] : [],
            'papers' => Note::PAPERS,
            'limits' => ['body' => Note::MAX_BODY, 'alt' => Note::MAX_ALT, 'recipients' => Note::MAX_RECIPIENTS, 'strokes' => Sketch::MAX_STROKES, 'points' => Sketch::MAX_POINTS],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $crewmates = Crewmates::for($user);

        $data = $request->validate([
            'recipients' => ['required', 'array', 'min:1', 'max:'.Note::MAX_RECIPIENTS],
            'recipients.*' => ['integer', 'distinct', Rule::in($crewmates->keys()->all())],
            'paper' => ['required', Rule::in(Note::PAPERS)],
            'sketch' => ['nullable', 'string', 'max:'.Sketch::MAX_BYTES],
            'body' => ['nullable', 'string', 'max:'.Note::MAX_BODY],
            'alt_text' => ['nullable', 'string', 'max:'.Note::MAX_ALT],
        ], [
            'recipients.required' => 'Who’s it for?',
            'recipients.*.in' => 'You can leave notes for crewmates who have Notes switched on.',
        ]);

        try {
            $sketch = isset($data['sketch']) ? Sketch::fromJson($data['sketch']) : null;
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['sketch' => $e->getMessage()]);
        }

        $body = isset($data['body']) ? trim($data['body']) : '';
        $body = $body === '' ? null : $body;
        $alt = isset($data['alt_text']) ? trim($data['alt_text']) : '';

        if ($sketch === null && $body === null) {
            throw ValidationException::withMessages(['body' => 'Draw something or write a few words first.']);
        }

        /** @var list<int> $recipients */
        $recipients = array_values(array_map('intval', $data['recipients']));

        SendNote::send($user, $recipients, $sketch, $body, $alt === '' ? null : $alt, $data['paper'], $request->ip());

        return to_route('notes.index')->with('status', 'Bottle’s away!');
    }

    public function keep(Request $request, int $copy): RedirectResponse
    {
        $row = self::copy($request, $copy);
        $row->update(['kept_at' => $row->kept_at ?? now(), 'dismissed_at' => null, 'seen_at' => $row->seen_at ?? now()]);

        return back();
    }

    public function unkeep(Request $request, int $copy): RedirectResponse
    {
        self::copy($request, $copy)->update(['kept_at' => null]);

        return back();
    }

    public function dismiss(Request $request, int $copy): RedirectResponse
    {
        $row = self::copy($request, $copy);
        $row->update(['dismissed_at' => now(), 'kept_at' => null, 'seen_at' => $row->seen_at ?? now()]);

        return back()->with('status', 'Note dismissed.');
    }

    public function restore(Request $request, int $copy): RedirectResponse
    {
        self::copy($request, $copy)->update(['dismissed_at' => null]);

        return back();
    }

    /** Delete your own copy now, rather than waiting for the 30-day purge. */
    public function forget(Request $request, int $copy): RedirectResponse
    {
        $row = self::copy($request, $copy);
        $noteId = $row->note_id;
        $row->delete();
        Note::query()->whereKey($noteId)->whereDoesntHave('recipients')->delete();

        return back();
    }

    public function heart(Request $request, int $copy): RedirectResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);
        self::copy($request, $copy)->update(['reaction' => $data['on'] ? NoteRecipient::HEART : null]);

        return back();
    }

    /** Delete for everyone: the sender's call, any time (spec §27). */
    public function destroy(Request $request, int $note): RedirectResponse
    {
        $row = $request->user()->sentNotes()->findOrFail($note);
        $count = $row->recipients()->count();
        $row->delete();

        AuditLog::record($request->user(), 'note.deleted_for_everyone', null, ['note_id' => $note, 'recipients' => $count], $request->ip());

        return back()->with('status', 'Deleted for everyone.');
    }

    public function alerts(Request $request): RedirectResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean']]);
        $user = $request->user();
        $on = (bool) $data['on'];

        if ($user->note_alerts !== $on) {
            $user->forceFill(['note_alerts' => $on])->save();
            AuditLog::record($user, $on ? 'notes.alerts.enabled' : 'notes.alerts.disabled', $user, [], $request->ip());
        }

        return back();
    }

    public function mute(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        $id = (int) $data['user_id'];

        // Only someone who could leave you a note, or already has.
        $known = Crewmates::for($user)->has($id)
            || $user->receivedNotes()->whereHas('note', fn ($q) => $q->where('sender_user_id', $id))->exists();

        abort_unless($known && $id !== $user->id, 404);

        if (Mutes::mute($user, $id)) {
            AuditLog::record($user, 'note.muted', $user, ['muted_user_id' => $id], $request->ip());
        }

        return back()->with('status', 'Muted. They won’t know.');
    }

    public function unmute(Request $request, int $muted): RedirectResponse
    {
        $user = $request->user();

        if (Mutes::unmute($user, $muted)) {
            AuditLog::record($user, 'note.unmuted', $user, ['muted_user_id' => $muted], $request->ip());
        }

        return back();
    }

    private static function copy(Request $request, int $id): NoteRecipient
    {
        return $request->user()->receivedNotes()->visible()->findOrFail($id);
    }

    /** Opening /notes or the Dashboard clears the new-note dot. */
    public static function markSeen(User $user): void
    {
        $user->receivedNotes()->visible()->whereNull('seen_at')->update(['seen_at' => now()]);
    }
}
