import { ago, describeNote, NotePaper } from '@/components/notes/note-paper';
import { ReceivedNoteCard, useDismiss, type ReceivedNote } from '@/components/notes/received-note';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type Paper } from '@/lib/notes';
import { cn } from '@/lib/utils';
import notes from '@/routes/notes';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Heart, PenLine } from 'lucide-react';
import { useState } from 'react';

interface SentNote {
    id: number;
    to: { name: string; hearted: boolean }[];
    paper: Paper;
    sketch: string | null;
    body: string | null;
    altText: string | null;
    via: string;
    createdAt: string | null;
}

interface Props {
    received: ReceivedNote[];
    sent: SentNote[];
    alerts: boolean;
    muted: { id: number; name: string }[];
    canSend: boolean;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Notes', href: '/notes' }];

type Tab = 'new' | 'kept' | 'sent';

function Wall({ children, label }: { children: React.ReactNode; label: string }) {
    return (
        <ul aria-label={label} className="grid grid-cols-2 gap-x-4 gap-y-5 sm:grid-cols-3">
            {children}
        </ul>
    );
}

/** Notes (spec §27): new, kept and sent — a wall of paper, never a list to tick. */
export default function NotesIndex({ received, sent, alerts, muted, canSend }: Props) {
    const { flash } = usePage<SharedData>().props;
    const [tab, setTab] = useState<Tab>('new');
    const { dismiss, toast } = useDismiss();

    const fresh = received.filter((n) => !n.kept && !n.dismissedAt);
    const kept = received.filter((n) => n.kept);
    const dismissed = received.filter((n) => n.dismissedAt);

    const tabs: { key: Tab; label: string; count?: number }[] = [
        { key: 'new', label: 'New', count: fresh.length },
        { key: 'kept', label: 'Kept' },
        { key: 'sent', label: 'Sent' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Notes" />

            <div className="mx-auto w-full max-w-2xl space-y-6 p-4 pb-28">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Notes</h1>
                        <p className="text-muted-foreground text-sm">Little notes for your crewmates — draw a squiggle or write a few words.</p>
                    </div>
                    {canSend && (
                        <Button asChild>
                            <Link href={notes.create.url()}>
                                <PenLine /> Leave a note
                            </Link>
                        </Button>
                    )}
                </div>

                {flash.status && (
                    <p role="status" className="bg-accent text-accent-foreground rounded-lg px-4 py-3 text-sm">
                        {flash.status}
                    </p>
                )}

                <div role="tablist" aria-label="Notes" className="bg-muted inline-flex rounded-lg p-1">
                    {tabs.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === t.key}
                            onClick={() => setTab(t.key)}
                            className={cn(
                                'rounded-md px-3 py-1.5 text-sm font-medium',
                                tab === t.key ? 'bg-background shadow-sm' : 'text-muted-foreground',
                            )}
                        >
                            {t.label}
                            {!!t.count && <span className="ml-1">({t.count})</span>}
                        </button>
                    ))}
                </div>

                {tab === 'new' &&
                    (fresh.length ? (
                        <Wall label="New notes">
                            {fresh.map((note) => (
                                <ReceivedNoteCard key={note.id} note={note} onDismiss={dismiss} />
                            ))}
                        </Wall>
                    ) : (
                        <p className="text-muted-foreground bg-card rounded-xl border p-4 text-sm">
                            No messages in a bottle right now.{' '}
                            {canSend && (
                                <Link href={notes.create.url()} className="text-primary font-medium">
                                    Leave one?
                                </Link>
                            )}
                        </p>
                    ))}

                {tab === 'kept' && (
                    <div className="space-y-6">
                        {kept.length ? (
                            <Wall label="Kept notes">
                                {kept.map((note) => (
                                    <ReceivedNoteCard key={note.id} note={note} onDismiss={dismiss} />
                                ))}
                            </Wall>
                        ) : (
                            <p className="text-muted-foreground bg-card rounded-xl border p-4 text-sm">
                                Notes you keep stay here, stuck to the wall.
                            </p>
                        )}

                        {dismissed.length > 0 && (
                            <section aria-labelledby="dismissed" className="space-y-3">
                                <h2 id="dismissed" className="text-xs font-bold tracking-wider uppercase">
                                    Recently dismissed
                                </h2>
                                <p className="text-muted-foreground text-sm">Gone for good 30 days after you dismiss them.</p>
                                <Wall label="Recently dismissed notes">
                                    {dismissed.map((note) => (
                                        <ReceivedNoteCard key={note.id} note={note} onDismiss={dismiss} />
                                    ))}
                                </Wall>
                            </section>
                        )}
                    </div>
                )}

                {tab === 'sent' &&
                    (sent.length ? (
                        <Wall label="Notes you've left">
                            {sent.map((note) => {
                                const to = note.to.map((r) => r.name.split(' ')[0]).join(', ');
                                const hearts = note.to.filter((r) => r.hearted).map((r) => r.name.split(' ')[0]);
                                return (
                                    <li key={note.id} className="space-y-2">
                                        <NotePaper
                                            paper={note.paper}
                                            sketch={note.sketch}
                                            body={note.body}
                                            seed={note.id}
                                            size="sm"
                                            label={`Note to ${to}, ${ago(note.createdAt)}: ${describeNote(note)}`}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            To {to} · {ago(note.createdAt)}
                                        </p>
                                        {hearts.length > 0 && (
                                            <p className="flex items-center gap-1 text-xs">
                                                <Heart className="size-3 fill-current text-red-600 dark:text-red-400" aria-hidden /> from{' '}
                                                {hearts.join(', ')}
                                            </p>
                                        )}
                                        <button
                                            type="button"
                                            className="text-destructive text-xs hover:underline"
                                            onClick={() => {
                                                if (confirm(`Delete this note for everyone? ${to} won’t see it any more.`)) {
                                                    router.delete(notes.destroy.url(note.id), { preserveScroll: true });
                                                }
                                            }}
                                        >
                                            Delete for everyone
                                        </button>
                                    </li>
                                );
                            })}
                        </Wall>
                    ) : (
                        <p className="text-muted-foreground bg-card rounded-xl border p-4 text-sm">You haven’t left any notes yet.</p>
                    ))}

                <section aria-labelledby="note-settings" className="bg-card space-y-4 rounded-xl border p-4">
                    <h2 id="note-settings" className="text-sm font-semibold">
                        Settings
                    </h2>
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="alerts"
                            checked={alerts}
                            onCheckedChange={(on) => router.patch(notes.alerts.url(), { on: on === true }, { preserveScroll: true })}
                        />
                        <div className="grid gap-1">
                            <Label htmlFor="alerts">Tell me when someone leaves me a note</Label>
                            <p className="text-muted-foreground text-xs">
                                A notification on devices you’ve set up for notifications — “Sam left you a note.” It never shows what the note says.
                                No emails.
                            </p>
                        </div>
                    </div>
                    {muted.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-sm font-medium">Muted</p>
                            <ul className="space-y-1">
                                {muted.map((person) => (
                                    <li key={person.id} className="flex items-center justify-between text-sm">
                                        {person.name}
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => router.delete(notes.unmute.url(person.id), { preserveScroll: true })}
                                        >
                                            Unmute
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                            <p className="text-muted-foreground text-xs">They aren’t told. Notes they leave while muted are never shown.</p>
                        </div>
                    )}
                </section>
            </div>
            {toast}
        </AppLayout>
    );
}
