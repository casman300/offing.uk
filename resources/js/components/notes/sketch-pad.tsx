import { Strokes } from '@/components/notes/note-paper';
import {
    GRID,
    MAX_POINTS,
    MAX_STROKES,
    MIN_GAP,
    pointCount,
    STREAMLINE,
    type Ink,
    type Paper,
    type Point,
    type Size,
    type Stroke,
} from '@/lib/notes';
import { useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';

/**
 * The drawing surface for a note (spec §27), reusable for boards and
 * journals later.
 *
 * - Pointer Events only: Touch Events are integer-rounded on WebKit, which
 *   makes strokes jittery. The pointer is captured, so a stroke that runs
 *   off the edge still ends cleanly.
 * - `touch-action: none` on this surface alone stops scrolling, pinch and
 *   double-tap zoom while drawing; the rest of the page scrolls as normal.
 * - Coalesced events, where the browser has them, fill in the samples
 *   between frames, so fast strokes and Apple Pencil stay smooth.
 * - Palm rejection, the web's way: once a pen has been used here, finger
 *   touches are ignored; a second finger never draws (primary pointer only).
 */
export function SketchPad({
    strokes,
    onChange,
    ink,
    size,
    paper,
    label,
}: {
    strokes: Stroke[];
    onChange: (strokes: Stroke[]) => void;
    ink: Ink;
    size: Size;
    paper: Paper;
    label: string;
}) {
    const surface = useRef<SVGSVGElement>(null);
    const penSeen = useRef(false);
    const active = useRef<number | null>(null);
    const [current, setCurrent] = useState<Stroke | null>(null);
    const currentRef = useRef<Stroke | null>(null);

    const full = strokes.length >= MAX_STROKES || pointCount(strokes) >= MAX_POINTS;

    const toGrid = (e: { clientX: number; clientY: number; pressure: number }, pen: boolean): Point | null => {
        const rect = surface.current?.getBoundingClientRect();
        if (!rect || rect.width === 0) return null;
        const x = Math.round(((e.clientX - rect.left) / rect.width) * GRID);
        const y = Math.round(((e.clientY - rect.top) / rect.height) * GRID);
        const clamp = (n: number) => Math.min(GRID, Math.max(0, n));
        return pen ? [clamp(x), clamp(y), Math.round(Math.min(1, Math.max(0, e.pressure)) * 100)] : [clamp(x), clamp(y)];
    };

    const ignored = (e: ReactPointerEvent) => !e.isPrimary || (penSeen.current && e.pointerType === 'touch');

    const down = (e: ReactPointerEvent<SVGSVGElement>) => {
        if (e.pointerType === 'pen') penSeen.current = true;
        if (ignored(e) || active.current !== null || full || (e.pointerType === 'mouse' && e.button !== 0)) return;

        e.preventDefault();
        try {
            e.currentTarget.setPointerCapture(e.pointerId);
        } catch {
            // The pointer is already gone (lifted mid-event); draw without capture rather than lose the stroke.
        }

        const pen = e.pointerType === 'pen';
        const point = toGrid(e, pen);
        if (!point) return;
        active.current = e.pointerId;
        currentRef.current = { ink, size, pressure: pen, points: [point] };
        setCurrent(currentRef.current);
    };

    const move = (e: ReactPointerEvent<SVGSVGElement>) => {
        if (e.pointerId !== active.current || !currentRef.current) return;
        e.preventDefault();

        const stroke = currentRef.current;
        const budget = MAX_POINTS - pointCount(strokes);
        const samples = typeof e.nativeEvent.getCoalescedEvents === 'function' ? e.nativeEvent.getCoalescedEvents() : [];
        const points = [...stroke.points];

        for (const sample of samples.length ? samples : [e.nativeEvent]) {
            if (points.length >= budget) break;
            const raw = toGrid(sample, stroke.pressure);
            if (!raw) continue;
            const last = points[points.length - 1];
            const x = Math.round(last[0] + (raw[0] - last[0]) * STREAMLINE);
            const y = Math.round(last[1] + (raw[1] - last[1]) * STREAMLINE);
            if (Math.hypot(x - last[0], y - last[1]) < MIN_GAP) continue;
            points.push(stroke.pressure ? [x, y, raw[2] ?? 0] : [x, y]);
        }

        currentRef.current = { ...stroke, points };
        setCurrent(currentRef.current);
    };

    const up = (e: ReactPointerEvent<SVGSVGElement>) => {
        if (e.pointerId !== active.current) return;
        active.current = null;
        const stroke = currentRef.current;
        currentRef.current = null;
        setCurrent(null);
        if (stroke && stroke.points.length > 0) onChange([...strokes, stroke]);
    };

    return (
        <svg
            ref={surface}
            viewBox={`0 0 ${GRID} ${GRID}`}
            role="img"
            aria-label={label}
            className="block aspect-square w-full cursor-crosshair touch-none rounded-sm shadow-md shadow-black/15 select-none"
            style={{ background: `var(--paper-${paper})`, WebkitTouchCallout: 'none', WebkitUserSelect: 'none' }}
            onPointerDown={down}
            onPointerMove={move}
            onPointerUp={up}
            onPointerCancel={up}
            onLostPointerCapture={up}
            onContextMenu={(e) => e.preventDefault()}
        >
            <Strokes strokes={current ? [...strokes, current] : strokes} />
        </svg>
    );
}
