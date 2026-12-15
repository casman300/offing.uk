import { ago, describeNote, NotePaper } from '@/components/notes/note-paper';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { type Paper } from '@/lib/notes';
import notes from '@/routes/notes';
import { Link, router } from '@inertiajs/react';
import { Heart, Pin, PinOff, Reply, VolumeX, X } from 'lucide-react';
import { useEffect, useState } from 'react';

export interface ReceivedNote {
    /** Your own copy's id. */
    id: number;
    from: { id: number; name: string };
    /** First names of anyone else it went to. */
    others: string[];
    paper: Paper;
    sketch: string | null;
    body: string | null;
    altText: string | null;
    via: string;
    kept: boolean;
    dismissedAt: string | null;
    hearted: boolean;
    createdAt: string | null;
}

export function noteLabel(note: ReceivedNote): string {
    const first = note.from.name.split(' ')[0];
    const others = note.others.length ? ` (also to ${note.others.join(', ')})` : '';
    return `Note from ${first}${others}, ${ago(note.createdAt)}: ${describeNote(note)}`;
}

const UNDO_MS = 10_000;

/** "Note dismissed · Undo" for ten seconds, as Shipshape does for ticks. */
export function useDismiss() {
    const [dismissed, setDismissed] = useState<number | null>(null);

    useEffect(() => {
        if (dismissed === null) return;
        const timer = setTimeout(() => setDismissed(null), UNDO_MS);
        return () => clearTimeout(timer);
    }, [dismissed]);

    const dismiss = (id: number) => router.patch(notes.dismiss.url(id), {}, { preserveScroll: true, onSuccess: () => setDismissed(id) });

    const toast =
        dismissed === null ? null : (
            <div
                role="status"
                className="fixed inset-x-4 bottom-4 z-50 mx-auto flex max-w-md items-center gap-2 rounded-xl bg-slate-900 py-2 pr-2 pl-4 text-white shadow-lg sm:bottom-6"
            >
                <p className="min-w-0 flex-1 text-sm">Note dismissed</p>
                <button
                    type="button"
                    onClick={() => {
                        router.patch(notes.restore.url(dismissed), {}, { preserveScroll: true });
                        setDismissed(null);
                    }}
                    className="h-10 rounded-lg bg-white px-4 text-sm font-semibold text-slate-900"
                >
                    Undo
                </button>
            </div>
        );

    return { dismiss, toast };
}

/**
 * A received note as a little paper square; tap for the full-size note with
 * Keep, Dismiss, Reply and ♥ (spec §27). Keep and dismiss are the only two
 * things a note can be — never done (spec §1).
 */
export function ReceivedNoteCard({ note, onDismiss }: { note: ReceivedNote; onDismiss: (id: number) => void }) {
    const [open, setOpen] = useState(false);
    const first = note.from.name.split(' ')[0];
    const opts = { preserveScroll: true };

    return (
        <li className="list-none">
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="focus-visible:ring-ring block w-full rounded-sm text-left focus-visible:ring-2 focus-visible:outline-hidden"
                aria-label={`${noteLabel(note)}. Open`}
            >
                <NotePaper paper={note.paper} sketch={note.sketch} body={note.body} label={noteLabel(note)} seed={note.id} size="sm" />
            </button>
            <p className="text-muted-foreground mt-2 truncate text-xs" aria-hidden>
                {first} · {ago(note.createdAt)}
                {note.hearted && ' · ♥'}
            </p>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-sm">
                    <DialogTitle>
                        From {note.from.name}
                        {note.via === 'ai' && <span className="text-muted-foreground text-sm font-normal"> · via Claude</span>}
                    </DialogTitle>
                    <DialogDescription>
                        {ago(note.createdAt)}
                        {note.others.length > 0 && ` · also to ${note.others.join(', ')}`}
                    </DialogDescription>
                    <NotePaper paper={note.paper} sketch={note.sketch} body={note.body} label={noteLabel(note)} size="lg" />
                    {note.altText && <p className="text-muted-foreground text-sm">“{note.altText}”</p>}

                    <div className="flex flex-wrap gap-2">
                        {note.dismissedAt ? (
                            <Button type="button" variant="secondary" onClick={() => router.patch(notes.restore.url(note.id), {}, opts)}>
                                Bring it back
                            </Button>
                        ) : note.kept ? (
                            <Button type="button" variant="secondary" onClick={() => router.patch(notes.unkeep.url(note.id), {}, opts)}>
                                <PinOff /> Unpin
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                onClick={() => router.patch(notes.keep.url(note.id), {}, { ...opts, onSuccess: () => setOpen(false) })}
                            >
                                <Pin /> Keep
                            </Button>
                        )}
                        {!note.dismissedAt && (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => {
                                    setOpen(false);
                                    onDismiss(note.id);
                                }}
                            >
                                <X /> Dismiss
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="ghost"
                            aria-pressed={note.hearted}
                            aria-label={note.hearted ? `Remove your heart` : `Send ${first} a heart`}
                            onClick={() => router.patch(notes.heart.url(note.id), { on: !note.hearted }, opts)}
                        >
                            <Heart className={note.hearted ? 'fill-current text-red-600 dark:text-red-400' : ''} />
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href={notes.create.url({ query: { to: note.from.id } })}>
                                <Reply /> Reply
                            </Link>
                        </Button>
                    </div>

                    <div className="flex justify-between border-t pt-3 text-xs">
                        <button
                            type="button"
                            className="text-muted-foreground inline-flex items-center gap-1 hover:underline"
                            onClick={() => {
                                if (confirm(`Stop showing notes from ${first}? They won’t be told.`)) {
                                    router.post(notes.mute.url(), { user_id: note.from.id }, { ...opts, onSuccess: () => setOpen(false) });
                                }
                            }}
                        >
                            <VolumeX className="size-3" /> Mute {first}
                        </button>
                        {note.dismissedAt && (
                            <button
                                type="button"
                                className="text-destructive hover:underline"
                                onClick={() => router.delete(notes.forget.url(note.id), { ...opts, onSuccess: () => setOpen(false) })}
                            >
                                Delete now
                            </button>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </li>
    );
}
