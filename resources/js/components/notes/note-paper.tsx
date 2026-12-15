import { decode, GRID, pathData, WIDTHS, type Paper, type Stroke } from '@/lib/notes';
import { cn } from '@/lib/utils';
import { useMemo, type ReactNode } from 'react';

/** The strokes as SVG paths. Shared by the drawing pad and every note on show. */
export function Strokes({ strokes }: { strokes: Stroke[] }) {
    return (
        <>
            {strokes.map((stroke, i) => (
                <path
                    key={i}
                    d={pathData(stroke.points)}
                    fill="none"
                    strokeWidth={WIDTHS[stroke.size]}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    style={{ stroke: `var(--ink-${stroke.ink})` }}
                />
            ))}
        </>
    );
}

/** A small stable tilt per note, so the wall looks stuck up by hand. */
function tilt(seed: number): number {
    return ((seed * 37) % 5) - 2;
}

/**
 * A note as paper: the drawing (if any) above the typed words (if any).
 * Announced as one image with everything a screen reader needs, since the
 * drawing itself can't be read (spec §27).
 */
export function NotePaper({
    paper,
    sketch,
    body,
    label,
    seed,
    size = 'md',
    className,
    children,
}: {
    paper: Paper;
    sketch: string | null;
    body: string | null;
    /** The accessible name, e.g. "Note from Sam, 2 hours ago: …". */
    label: string;
    /** Tilts the note a little; leave out for no tilt. */
    seed?: number;
    size?: 'sm' | 'md' | 'lg';
    className?: string;
    children?: ReactNode;
}) {
    const strokes = useMemo(() => decode(sketch), [sketch]);

    return (
        <figure
            role="img"
            aria-label={label}
            className={cn(
                'relative flex aspect-square flex-col overflow-hidden rounded-sm shadow-md shadow-black/15 motion-safe:transition-transform',
                size === 'sm' && 'p-2 text-xs',
                size === 'md' && 'p-3 text-sm',
                size === 'lg' && 'p-4 text-lg',
                className,
            )}
            style={{
                background: `var(--paper-${paper})`,
                color: 'var(--ink-charcoal)',
                transform: seed === undefined ? undefined : `rotate(${tilt(seed)}deg)`,
            }}
        >
            {strokes.length > 0 && (
                <svg viewBox={`0 0 ${GRID} ${GRID}`} className="min-h-0 w-full flex-1" aria-hidden preserveAspectRatio="xMidYMid meet">
                    <Strokes strokes={strokes} />
                </svg>
            )}
            {body && (
                <p
                    aria-hidden
                    className={cn('leading-snug break-words whitespace-pre-wrap', strokes.length > 0 ? 'mt-1 line-clamp-3 shrink-0' : 'my-auto')}
                >
                    {body}
                </p>
            )}
            {children}
        </figure>
    );
}

/** "a drawing — 'cat asleep'. Text: fed the cat." */
export function describeNote(note: { sketch: string | null; body: string | null; altText: string | null; via?: string }): string {
    const parts: string[] = [];
    if (note.sketch) parts.push(note.altText ? `a drawing: ${note.altText}` : 'a drawing with no description');
    if (note.body) parts.push(`${note.sketch ? 'Text: ' : ''}${note.body}`);
    return parts.join('. ');
}

export function ago(iso: string | null): string {
    if (!iso) return '';
    const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
    if (minutes < 1) return 'just now';
    if (minutes < 60) return `${minutes} min ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 24) return `${hours}h ago`;
    const days = Math.round(hours / 24);
    if (days < 7) return `${days}d ago`;
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
}
