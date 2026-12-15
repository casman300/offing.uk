<?php

use App\Support\Notes\Sketch;

function sketchJson(array $strokes): string
{
    return json_encode(['v' => 1, 'strokes' => $strokes]);
}

it('accepts a good sketch and writes it back out the same', function () {
    $json = sketchJson([
        ['ink' => 'blue', 'size' => 'm', 'p' => false, 'pts' => [100, 100, 10, 5, 10, -5]],
        ['ink' => 'red', 'size' => 'l', 'p' => true, 'pts' => [500, 500, 40, 3, -2, 42]],
    ]);

    $sketch = Sketch::fromJson($json);

    expect($sketch)->not->toBeNull()
        ->and($sketch->toJson())->toBe($json)
        ->and($sketch->pointCount())->toBe(5)
        ->and($sketch->strokes[0]['points'])->toBe([[100, 100], [110, 105], [120, 100]]);
});

it('drops empty strokes and treats a sketch with none as no sketch', function () {
    expect(Sketch::fromJson(sketchJson([['ink' => 'blue', 'size' => 's', 'p' => false, 'pts' => []]])))->toBeNull();

    $sketch = Sketch::fromJson(sketchJson([
        ['ink' => 'blue', 'size' => 's', 'p' => false, 'pts' => []],
        ['ink' => 'green', 'size' => 's', 'p' => false, 'pts' => [1, 1]],
    ]));
    expect($sketch->strokes)->toHaveCount(1);
});

it('refuses junk', function (string $json) {
    Sketch::fromJson($json);
})->throws(InvalidArgumentException::class)->with([
    'not json' => ['nope'],
    'wrong version' => [json_encode(['v' => 2, 'strokes' => []])],
    'strokes not a list' => [json_encode(['v' => 1, 'strokes' => ['a' => 1]])],
    'unknown ink' => [sketchJson([['ink' => '#f00', 'size' => 'm', 'p' => false, 'pts' => [1, 1]]])],
    'css in ink' => [sketchJson([['ink' => 'red;background:url(x)', 'size' => 'm', 'p' => false, 'pts' => [1, 1]]])],
    'unknown size' => [sketchJson([['ink' => 'red', 'size' => 'xl', 'p' => false, 'pts' => [1, 1]]])],
    'pressure flag missing' => [sketchJson([['ink' => 'red', 'size' => 'm', 'pts' => [1, 1]]])],
    'floats' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [1.5, 1]]])],
    'strings' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => ['1', 1]]])],
    'nested' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [[1, 1]]]])],
    'odd count' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [1, 1, 1]]])],
    'off the grid' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [1001, 1]]])],
    'negative' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [-1, 1]]])],
    'delta walks off the grid' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => false, 'pts' => [990, 10, 20, 0]]])],
    'pressure over 100' => [sketchJson([['ink' => 'red', 'size' => 'm', 'p' => true, 'pts' => [1, 1, 101]]])],
    'too deep' => ['{"v":1,"strokes":[{"pts":[[[[[[1]]]]]]}]}'],
]);

it('caps strokes, points and bytes', function () {
    $stroke = ['ink' => 'red', 'size' => 's', 'p' => false, 'pts' => [1, 1]];

    expect(fn () => Sketch::fromJson(sketchJson(array_fill(0, Sketch::MAX_STROKES + 1, $stroke))))->toThrow(InvalidArgumentException::class, 'a lot of ink');

    // 6,001 points in strokes of 100 (each point a 0,0 delta after the first).
    $long = ['ink' => 'red', 'size' => 's', 'p' => false, 'pts' => array_merge([1, 1], array_fill(0, 198, 0))];
    expect(fn () => Sketch::fromJson(sketchJson([...array_fill(0, 60, $long), $stroke])))->toThrow(InvalidArgumentException::class, 'a lot of ink');

    expect(fn () => Sketch::fromJson(str_repeat(' ', Sketch::MAX_BYTES + 1)))->toThrow(InvalidArgumentException::class, 'a lot of ink');
});
