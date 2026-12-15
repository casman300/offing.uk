import InputError from '@/components/input-error';
import { SketchPad } from '@/components/notes/sketch-pad';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { encode, INK_LABELS, INKS, PAPER_LABELS, pointCount, SIZE_LABELS, SIZES, type Ink, type Paper, type Size, type Stroke } from '@/lib/notes';
import { cn } from '@/lib/utils';
import notes from '@/routes/notes';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eraser, Send, Undo2 } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

interface Crewmate {
    id: number;
    name: string;
}

interface Props {
    crewmates: Crewmate[];
    crews: { id: number; name: string; members: number[] }[];
    to: number[];
    papers: Paper[];
    limits: { body: number; alt: number; recipients: number; strokes: number; points: number };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Notes', href: '/notes' },
    { title: 'Leave a note', href: '/notes/new' },
];

const chip = (on: boolean) =>
    cn(
        'focus-visible:ring-ring inline-flex h-9 items-center rounded-full border px-3 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-hidden',
        on ? 'bg-primary text-primary-foreground border-primary' : 'bg-background hover:bg-accent',
    );

/** Leave a note (spec §27): who it's for, then the paper — draw, type, or both. */
export default function CreateNote({ crewmates, crews, to, papers, limits }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [recipients, setRecipients] = useState<number[]>(to);
    const [paper, setPaper] = useState<Paper>(papers[0]);
    const [ink, setInk] = useState<Ink>('charcoal');
    const [size, setSize] = useState<Size>('m');
    const [strokes, setStrokes] = useState<Stroke[]>([]);
    const [history, setHistory] = useState<Stroke[][]>([]);
    const [body, setBody] = useState('');
    const [altText, setAltText] = useState('');
    const [sending, setSending] = useState(false);

    const toggle = (id: number) =>
        setRecipients((current) => (current.includes(id) ? current.filter((r) => r !== id) : [...current, id].slice(0, limits.recipients)));

    const draw = (next: Stroke[]) => {
        setHistory((h) => [...h, strokes]);
        setStrokes(next);
    };
    const undo = () => {
        setStrokes(history[history.length - 1] ?? []);
        setHistory((h) => h.slice(0, -1));
    };
    const clear = () => draw([]);

    const empty = strokes.length === 0 && body.trim() === '';
    const nearlyFull = strokes.length >= limits.strokes || pointCount(strokes) >= limits.points;

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        if (empty || recipients.length === 0) return;
        router.post(
            notes.store.url(),
            {
                recipients,
                paper,
                sketch: strokes.length ? encode(strokes) : null,
                body: body.trim() || null,
                alt_text: strokes.length && altText.trim() ? altText.trim() : null,
            },
            { onStart: () => setSending(true), onFinish: () => setSending(false) },
        );
    };

    const names = crewmates.filter((c) => recipients.includes(c.id)).map((c) => c.name.split(' ')[0]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Leave a note" />

            <form onSubmit={submit} className="mx-auto w-full max-w-md space-y-5 p-4 pb-28">
                <h1 className="text-2xl font-semibold tracking-tight">Leave a note</h1>

                {crewmates.length === 0 ? (
                    <p className="bg-card rounded-xl border p-4 text-sm">
                        Notes go to crewmates who have Notes switched on. Once someone aboard a crew with you has it, you can leave them one here.
                    </p>
                ) : (
                    <fieldset className="space-y-2">
                        <legend className="mb-2 text-sm font-medium">Who’s it for?</legend>
                        <div className="flex flex-wrap gap-2">
                            {crewmates.map((mate) => (
                                <button
                                    key={mate.id}
                                    type="button"
                                    aria-pressed={recipients.includes(mate.id)}
                                    onClick={() => toggle(mate.id)}
                                    className={chip(recipients.includes(mate.id))}
                                >
                                    {mate.name}
                                </button>
                            ))}
                        </div>
                        {crews.some((crew) => crew.members.length > 1) && (
                            <div className="flex flex-wrap gap-2 text-sm">
                                {crews
                                    .filter((crew) => crew.members.length > 1)
                                    .map((crew) => (
                                        <button
                                            key={crew.id}
                                            type="button"
                                            onClick={() => setRecipients(crew.members.slice(0, limits.recipients))}
                                            className="text-primary font-medium underline-offset-4 hover:underline"
                                        >
                                            Everyone in {crew.name}
                                        </button>
                                    ))}
                            </div>
                        )}
                        <InputError message={errors.recipients ?? errors['recipients.0']} />
                    </fieldset>
                )}

                <div className="space-y-3">
                    <SketchPad
                        strokes={strokes}
                        onChange={draw}
                        ink={ink}
                        size={size}
                        paper={paper}
                        label={
                            strokes.length
                                ? `Drawing area, ${strokes.length} stroke${strokes.length === 1 ? '' : 's'}`
                                : 'Drawing area, empty. Draw with a finger, pen or mouse, or type below.'
                        }
                    />
                    <InputError message={errors.sketch} />
                    {nearlyFull && <p className="text-muted-foreground text-sm">That’s a lot of ink — the paper’s full.</p>}

                    <div className="flex flex-wrap items-center gap-3">
                        <div role="radiogroup" aria-label="Ink" className="flex gap-1">
                            {INKS.map((key) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="radio"
                                    aria-checked={ink === key}
                                    aria-label={INK_LABELS[key]}
                                    onClick={() => setInk(key)}
                                    className={cn(
                                        'focus-visible:ring-ring size-8 rounded-full border-2 focus-visible:ring-2 focus-visible:outline-hidden',
                                        ink === key ? 'border-foreground' : 'border-transparent',
                                    )}
                                >
                                    <span className="m-auto block size-5 rounded-full" style={{ background: `var(--ink-${key})` }} />
                                </button>
                            ))}
                        </div>
                        <div role="radiogroup" aria-label="Pen size" className="flex gap-1">
                            {SIZES.map((key) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="radio"
                                    aria-checked={size === key}
                                    aria-label={SIZE_LABELS[key]}
                                    onClick={() => setSize(key)}
                                    className={cn(
                                        'focus-visible:ring-ring flex size-8 items-center justify-center rounded-full border-2 focus-visible:ring-2 focus-visible:outline-hidden',
                                        size === key ? 'border-foreground' : 'border-transparent',
                                    )}
                                >
                                    <span
                                        className="bg-foreground block rounded-full"
                                        style={{ width: { s: 4, m: 8, l: 14 }[key], height: { s: 4, m: 8, l: 14 }[key] }}
                                    />
                                </button>
                            ))}
                        </div>
                        <div className="ml-auto flex gap-1">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                onClick={undo}
                                disabled={history.length === 0}
                                aria-label="Undo last stroke"
                            >
                                <Undo2 />
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                onClick={clear}
                                disabled={strokes.length === 0}
                                aria-label="Clear the drawing"
                            >
                                <Eraser />
                            </Button>
                        </div>
                    </div>

                    <div role="radiogroup" aria-label="Paper" className="flex gap-2">
                        {papers.map((key) => (
                            <button
                                key={key}
                                type="button"
                                role="radio"
                                aria-checked={paper === key}
                                aria-label={`${PAPER_LABELS[key]} paper`}
                                onClick={() => setPaper(key)}
                                className={cn(
                                    'focus-visible:ring-ring size-8 rounded-sm border-2 shadow-sm focus-visible:ring-2 focus-visible:outline-hidden',
                                    paper === key ? 'border-foreground' : 'border-transparent',
                                )}
                                style={{ background: `var(--paper-${key})` }}
                            />
                        ))}
                    </div>
                </div>

                {strokes.length > 0 && (
                    <div className="space-y-1">
                        <Label htmlFor="alt_text">Describe your drawing (optional)</Label>
                        <input
                            id="alt_text"
                            value={altText}
                            maxLength={limits.alt}
                            onChange={(e) => setAltText(e.target.value)}
                            placeholder="e.g. the cat asleep on the sofa"
                            className="border-input bg-background focus-visible:ring-ring h-10 w-full rounded-md border px-3 text-base focus-visible:ring-2 focus-visible:outline-hidden md:text-sm"
                        />
                        <p className="text-muted-foreground text-xs">Helps anyone who uses a screen reader.</p>
                    </div>
                )}

                <div className="space-y-1">
                    <Label htmlFor="body">{strokes.length ? 'Add a few words (optional)' : 'Or type it'}</Label>
                    <textarea
                        id="body"
                        value={body}
                        maxLength={limits.body}
                        rows={3}
                        onChange={(e) => setBody(e.target.value)}
                        placeholder="Fed the cat 🐟"
                        className="border-input bg-background focus-visible:ring-ring w-full rounded-md border px-3 py-2 text-base focus-visible:ring-2 focus-visible:outline-hidden md:text-sm"
                    />
                    <div className="flex justify-between">
                        <InputError message={errors.body} />
                        <span className="text-muted-foreground ml-auto text-xs">
                            {body.length}/{limits.body}
                        </span>
                    </div>
                </div>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={sending || empty || recipients.length === 0}>
                        <Send /> {names.length ? `Leave it for ${names.join(', ')}` : 'Leave it'}
                    </Button>
                    <Link href={notes.index.url()} className="text-muted-foreground text-sm">
                        Cancel
                    </Link>
                </div>
            </form>
        </AppLayout>
    );
}
