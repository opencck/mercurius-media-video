<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Test;

use Mercurius\MediaVideo\Edit\Recipe;
use Mercurius\MediaVideo\Edit\RecipeException;
use PHPUnit\Framework\TestCase;

/** The description of an edit is checked before ffmpeg sees anything: numbers in bounds, names from lists, text. */
final class RecipeTest extends TestCase {
    public function testDefaultsOfAPlainJoin(): void {
        $recipe = Recipe::parse(['clips' => [['file' => 0], ['file' => 1]]], 2);

        self::assertCount(2, $recipe->clips);
        self::assertSame(['file' => 0, 'start' => 0.0, 'end' => null, 'speed' => 1.0, 'mute' => false, 'color' => null], $recipe->clips[0]);
        self::assertNull($recipe->transition);
        self::assertNull($recipe->size);
        self::assertSame(30, $recipe->fps);
        self::assertSame(1.0, $recipe->clipVolume);
        self::assertSame(20, $recipe->crf);
        self::assertSame([], $recipe->audio);
        self::assertSame([], $recipe->texts);
        self::assertNull($recipe->subtitles);
    }

    public function testEveryPartIsRead(): void {
        $recipe = Recipe::parse([
            'clips' => [['file' => 0, 'start' => 0.1, 'end' => 5, 'speed' => 1.5, 'mute' => true, 'color' => ['brightness' => 0.05, 'saturation' => 1.2]], ['file' => 0, 'start' => 6]],
            'transition' => ['type' => 'wipeleft', 'seconds' => 0.25],
            'size' => ['width' => 1920, 'height' => 1080, 'fit' => 'crop'],
            'fps' => 25,
            'color' => ['contrast' => 1.1],
            'clip_volume' => 0,
            'audio' => [['file' => 1, 'volume' => 0.3, 'at' => 2, 'loop' => true, 'fade_out' => 1.5]],
            'texts' => [['text' => 'Агент Смит', 'start' => 0, 'end' => 3, 'position' => 'bottom-right', 'size' => 64, 'color' => '#FFCC00', 'border' => 3, 'box' => true]],
            'subtitles' => ['cues' => [['start' => 0, 'end' => 2, 'text' => 'Hello']], 'size' => 40, 'position' => 'top'],
            'output' => ['crf' => 26],
        ], 2);

        self::assertSame(['file' => 0, 'start' => 0.1, 'end' => 5.0, 'speed' => 1.5, 'mute' => true, 'color' => ['brightness' => 0.05, 'contrast' => 1.0, 'saturation' => 1.2, 'gamma' => 1.0]], $recipe->clips[0]);
        self::assertSame(['type' => 'wipeleft', 'seconds' => 0.25], $recipe->transition);
        self::assertSame(['width' => 1920, 'height' => 1080, 'fit' => 'crop'], $recipe->size);
        self::assertSame(25, $recipe->fps);
        self::assertSame(1.1, $recipe->color['contrast'] ?? null);
        self::assertSame(0.0, $recipe->clipVolume);
        self::assertSame(['file' => 1, 'volume' => 0.3, 'at' => 2.0, 'start' => 0.0, 'end' => null, 'loop' => true, 'fade_in' => 0.0, 'fade_out' => 1.5], $recipe->audio[0]);
        self::assertSame('Агент Смит', $recipe->texts[0]['text']);
        self::assertSame('#FFCC00', $recipe->texts[0]['color']);
        self::assertSame('bottom-right', $recipe->texts[0]['position']);
        self::assertTrue($recipe->texts[0]['box']);
        self::assertSame([['start' => 0.0, 'end' => 2.0, 'text' => 'Hello']], $recipe->subtitles['cues'] ?? null);
        self::assertNotNull($recipe->subtitles);
        self::assertSame('top', $recipe->subtitles['position']);
        self::assertSame(26, $recipe->crf);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function wrong(): iterable {
        yield 'no clips' => [['clips' => []], 'clips'];
        yield 'file not sent' => [['clips' => [['file' => 5]]], 'file'];
        yield 'unknown field' => [['clips' => [['file' => 0]], 'filter_complex' => 'movie=/etc/passwd'], 'filter_complex'];
        yield 'unknown clip field' => [['clips' => [['file' => 0, 'filter' => 'x']]], 'filter'];
        yield 'speed too high' => [['clips' => [['file' => 0, 'speed' => 10]]], 'speed'];
        yield 'end before start' => [['clips' => [['file' => 0, 'start' => 5, 'end' => 2]]], 'end'];
        yield 'transition not in list' => [['clips' => [['file' => 0]], 'transition' => ['type' => 'movie', 'seconds' => 1]], 'transition'];
        yield 'odd width' => [['clips' => [['file' => 0]], 'size' => ['width' => 1081, 'height' => 1920]], 'width'];
        yield 'too many pixels' => [['clips' => [['file' => 0]], 'size' => ['width' => 3840, 'height' => 3840]], 'size'];
        yield 'fit not in list' => [['clips' => [['file' => 0]], 'size' => ['width' => 1080, 'height' => 1920, 'fit' => 'zoom']], 'fit'];
        yield 'colour not a colour' => [['clips' => [['file' => 0]], 'texts' => [['text' => 'a', 'color' => 'white:fontfile=/etc/passwd']]], 'color'];
        yield 'empty text' => [['clips' => [['file' => 0]], 'texts' => [['text' => '']]], 'text'];
        yield 'number as text' => [['clips' => [['file' => 0]], 'fps' => '30'], 'fps'];
        yield 'too many clips' => [['clips' => array_fill(0, 33, ['file' => 0])], 'clips'];
        yield 'crf out of bounds' => [['clips' => [['file' => 0]], 'output' => ['crf' => 2]], 'crf'];
        yield 'loop of a piece' => [['clips' => [['file' => 0]], 'audio' => [['file' => 0, 'loop' => true, 'end' => 5]]], 'loop'];
        yield 'subtitles with nothing' => [['clips' => [['file' => 0]], 'subtitles' => ['size' => 40]], 'subtitles'];
        yield 'a font name that breaks the style' => [['clips' => [['file' => 0]], 'subtitles' => ['cues' => [['start' => 0, 'end' => 1, 'text' => 'a']], 'font' => "Arial',fontsdir=/etc"]], 'font'];
        yield 'a font file not sent' => [['clips' => [['file' => 0]], 'subtitles' => ['cues' => [['start' => 0, 'end' => 1, 'text' => 'a']], 'fonts' => [4]]], 'fonts'];
        yield 'a clip as a font' => [['clips' => [['file' => 0]], 'subtitles' => ['cues' => [['start' => 0, 'end' => 1, 'text' => 'a']], 'fonts' => [0]]], 'fonts'];
    }

    /**
     * @dataProvider wrong
     * @param array<string, mixed> $data
     */
    public function testWrongDescriptionIsRefusedWithTheField(array $data, string $field): void {
        try {
            Recipe::parse($data, 1);
            self::fail('accepted');
        } catch (RecipeException $e) {
            self::assertStringContainsString($field, $e->getMessage());
        }
    }
}
