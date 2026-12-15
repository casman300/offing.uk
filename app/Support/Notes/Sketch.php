<?php

namespace App\Support\Notes;

use InvalidArgumentException;

/**
 * A note's drawing (spec §27): strokes on a fixed 1000 × 1000 grid.
 *
 *     {"v":1,"strokes":[{"ink":"blue","size":"m","p":true,"pts":[512,300,40, 3,-2,42, …]}]}
 *
 * `pts` is a flat list of integers: x, y (and pressure 0–100 when `p` is
 * true) for the first point, then deltas from the previous point. Ink and
 * size are keys, never colours or numbers, so a note can't carry CSS and
 * the theme decides what "blue" looks like in dark mode.
 *
 * The server never stores what the browser sent: fromJson() checks every
 * number and caps, and toJson() writes it back out canonically. The browser
 * draws it as SVG paths built from these integers — no markup is ever
 * stored or served, so there's nothing to sanitise.
 */
final class Sketch
{
    public const VERSION = 1;

    public const GRID = 1000;

    public const MAX_STROKES = 150;

    public const MAX_POINTS = 6000;

    public const MAX_BYTES = 65536;

    public const INKS = ['charcoal', 'blue', 'red', 'green'];

    public const SIZES = ['s', 'm', 'l'];

    /**
     * @param  list<array{ink: string, size: string, pressure: bool, points: list<array{0: int, 1: int, 2?: int}>}>  $strokes
     */
    private function __construct(public readonly array $strokes) {}

    /**
     * Parse and check a sketch from the browser. Returns null when there's
     * nothing left to draw (every stroke empty); throws when it's junk or
     * over a cap.
     *
     * @throws InvalidArgumentException with a message fit to show the user
     */
    public static function fromJson(string $json): ?self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException("That's a lot of ink. Try a smaller note.");
        }

        $data = json_decode($json, true, 6);

        if (! is_array($data) || ($data['v'] ?? null) !== self::VERSION || ! isset($data['strokes']) || ! is_array($data['strokes']) || ! array_is_list($data['strokes'])) {
            throw new InvalidArgumentException('That drawing couldn’t be read. Try again?');
        }

        if (count($data['strokes']) > self::MAX_STROKES) {
            throw new InvalidArgumentException("That's a lot of ink. Try a smaller note.");
        }

        $strokes = [];
        $total = 0;

        foreach ($data['strokes'] as $stroke) {
            $parsed = self::stroke($stroke);

            if ($parsed === null) {
                continue;
            }

            $total += count($parsed['points']);

            if ($total > self::MAX_POINTS) {
                throw new InvalidArgumentException("That's a lot of ink. Try a smaller note.");
            }

            $strokes[] = $parsed;
        }

        return $strokes === [] ? null : new self($strokes);
    }

    /**
     * @return array{ink: string, size: string, pressure: bool, points: list<array{0: int, 1: int, 2?: int}>}|null
     */
    private static function stroke(mixed $stroke): ?array
    {
        $bad = new InvalidArgumentException('That drawing couldn’t be read. Try again?');

        if (! is_array($stroke) || ! in_array($stroke['ink'] ?? null, self::INKS, true) || ! in_array($stroke['size'] ?? null, self::SIZES, true)
            || ! is_bool($stroke['p'] ?? null) || ! isset($stroke['pts']) || ! is_array($stroke['pts']) || ! array_is_list($stroke['pts'])) {
            throw $bad;
        }

        $pressure = $stroke['p'];
        $width = $pressure ? 3 : 2;
        $pts = $stroke['pts'];

        if (count($pts) % $width !== 0 || count($pts) > self::MAX_POINTS * $width) {
            throw $bad;
        }

        $points = [];
        $x = $y = 0;

        for ($i = 0; $i < count($pts); $i += $width) {
            foreach (array_slice($pts, $i, $width) as $n) {
                if (! is_int($n)) {
                    throw $bad;
                }
            }

            [$x, $y] = $i === 0 ? [$pts[0], $pts[1]] : [$x + $pts[$i], $y + $pts[$i + 1]];

            if ($x < 0 || $x > self::GRID || $y < 0 || $y > self::GRID) {
                throw $bad;
            }

            $point = [$x, $y];

            if ($pressure) {
                if ($pts[$i + 2] < 0 || $pts[$i + 2] > 100) {
                    throw $bad;
                }
                $point[] = $pts[$i + 2];
            }

            $points[] = $point;
        }

        return $points === [] ? null : ['ink' => $stroke['ink'], 'size' => $stroke['size'], 'pressure' => $pressure, 'points' => $points];
    }

    public function toJson(): string
    {
        $strokes = array_map(function (array $stroke) {
            $pts = [];
            $prev = null;

            foreach ($stroke['points'] as $point) {
                $pts[] = $prev === null ? $point[0] : $point[0] - $prev[0];
                $pts[] = $prev === null ? $point[1] : $point[1] - $prev[1];

                if ($stroke['pressure']) {
                    $pts[] = $point[2] ?? 0;
                }

                $prev = $point;
            }

            return ['ink' => $stroke['ink'], 'size' => $stroke['size'], 'p' => $stroke['pressure'], 'pts' => $pts];
        }, $this->strokes);

        return (string) json_encode(['v' => self::VERSION, 'strokes' => $strokes]);
    }

    public function pointCount(): int
    {
        return array_sum(array_map(fn (array $stroke) => count($stroke['points']), $this->strokes));
    }
}
