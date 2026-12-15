/**
 * Notes (spec §27): the sketch format and how it's drawn.
 *
 * A sketch is strokes on a fixed 1000 × 1000 grid, so a note drawn on an
 * iPad looks the same on a phone. On the wire each stroke's points are a
 * flat list of integers — x, y (and pressure 0–100 for a pen) for the first
 * point, then deltas — and the server re-checks and re-writes every number
 * (App\Support\Notes\Sketch). Drawing it is SVG paths built from those
 * integers here: no markup is ever stored, so nothing needs sanitising and
 * the CSP stays happy.
 */

export const GRID = 1000;
export const MAX_STROKES = 150;
export const MAX_POINTS = 6000;

export const INKS = ['charcoal', 'blue', 'red', 'green'] as const;
export const SIZES = ['s', 'm', 'l'] as const;
export const PAPERS = ['lemon', 'rose', 'sky', 'mint', 'peach'] as const;

export type Ink = (typeof INKS)[number];
export type Size = (typeof SIZES)[number];
export type Paper = (typeof PAPERS)[number];

/** Stroke widths in grid units: a fine pen, a felt tip, a marker. */
export const WIDTHS: Record<Size, number> = { s: 6, m: 12, l: 24 };

export const INK_LABELS: Record<Ink, string> = { charcoal: 'Charcoal', blue: 'Blue', red: 'Red', green: 'Green' };
export const SIZE_LABELS: Record<Size, string> = { s: 'Fine', m: 'Medium', l: 'Thick' };
export const PAPER_LABELS: Record<Paper, string> = { lemon: 'Lemon', rose: 'Rose', sky: 'Sky', mint: 'Mint', peach: 'Peach' };

/** [x, y] or [x, y, pressure] in grid units. */
export type Point = [number, number] | [number, number, number];

export interface Stroke {
    ink: Ink;
    size: Size;
    /** Pen strokes carry pressure (stored for later; v1 draws constant width). */
    pressure: boolean;
    points: Point[];
}

interface WireStroke {
    ink: Ink;
    size: Size;
    p: boolean;
    pts: number[];
}

export function encode(strokes: Stroke[]): string {
    const wire: WireStroke[] = strokes.map((stroke) => {
        const pts: number[] = [];
        let prev: Point | null = null;
        for (const point of stroke.points) {
            pts.push(prev ? point[0] - prev[0] : point[0], prev ? point[1] - prev[1] : point[1]);
            if (stroke.pressure) pts.push(point[2] ?? 0);
            prev = point;
        }
        return { ink: stroke.ink, size: stroke.size, p: stroke.pressure, pts };
    });

    return JSON.stringify({ v: 1, strokes: wire });
}

/** The server only ever hands back sketches it has checked; anything odd draws as nothing. */
export function decode(json: string | null): Stroke[] {
    if (!json) return [];
    try {
        const data = JSON.parse(json) as { v: number; strokes: WireStroke[] };
        if (data.v !== 1 || !Array.isArray(data.strokes)) return [];

        return data.strokes.map((wire) => {
            const step = wire.p ? 3 : 2;
            const points: Point[] = [];
            let x = 0;
            let y = 0;
            for (let i = 0; i < wire.pts.length; i += step) {
                x = i === 0 ? wire.pts[0] : x + wire.pts[i];
                y = i === 0 ? wire.pts[1] : y + wire.pts[i + 1];
                points.push(wire.p ? [x, y, wire.pts[i + 2]] : [x, y]);
            }
            return { ink: wire.ink, size: wire.size, pressure: wire.p, points };
        });
    } catch {
        return [];
    }
}

/**
 * Smooth path through the points: quadratic curves via each point to the
 * midpoint of the next, which rounds off the corners between samples. A
 * single point becomes a dot (a zero-length line with round caps).
 */
export function pathData(points: Point[]): string {
    if (points.length === 0) return '';
    const [x0, y0] = points[0];
    if (points.length === 1) return `M${x0} ${y0}L${x0} ${y0}`;
    if (points.length === 2) return `M${x0} ${y0}L${points[1][0]} ${points[1][1]}`;

    let d = `M${x0} ${y0}`;
    for (let i = 1; i < points.length - 1; i++) {
        const [x, y] = points[i];
        const [nx, ny] = points[i + 1];
        d += `Q${x} ${y} ${Math.round((x + nx) / 2)} ${Math.round((y + ny) / 2)}`;
    }
    const last = points[points.length - 1];
    return `${d}L${last[0]} ${last[1]}`;
}

/** Ease each new sample towards the last kept point; takes the shake out of fast strokes. */
export const STREAMLINE = 0.5;

/** Samples closer than this (grid units) to the last kept point are dropped. */
export const MIN_GAP = 3;

export function pointCount(strokes: Stroke[]): number {
    return strokes.reduce((total, stroke) => total + stroke.points.length, 0);
}
