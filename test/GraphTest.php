<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Test;

use Mercurius\MediaVideo\Edit\Graph;
use Mercurius\MediaVideo\Edit\Recipe;
use Mercurius\MediaVideo\Edit\RecipeException;
use PHPUnit\Framework\TestCase;

/** The filter graph ffmpeg gets is built by the service from the checked description and the lengths of the inputs. */
final class GraphTest extends TestCase {
    private const DIR = '/tmp/work';
    private const VIDEO = ['seconds' => 5.0, 'width' => 720, 'height' => 1280, 'video' => true, 'audio' => true];
    private const SILENT = ['seconds' => 5.0, 'width' => 720, 'height' => 1280, 'video' => true, 'audio' => false];
    private const MUSIC = ['seconds' => 60.0, 'width' => 0, 'height' => 0, 'video' => false, 'audio' => true];
    private const FONT = ['seconds' => 0.0, 'width' => 0, 'height' => 0, 'video' => false, 'audio' => false];

    /**
     * @param array<string, mixed> $data
     * @param list<array{seconds: float, width: int, height: int, video: bool, audio: bool}> $inputs
     */
    private static function plan(array $data, array $inputs): \Mercurius\MediaVideo\Edit\EditPlan {
        return (new Graph('/fonts/DejaVuSans-Bold.ttf'))->build(Recipe::parse($data, count($inputs)), $inputs, self::DIR);
    }

    private static function graphOf(\Mercurius\MediaVideo\Edit\EditPlan $plan): string {
        $at = array_search('-filter_complex', $plan->args, true);
        self::assertIsInt($at);
        return $plan->args[$at + 1];
    }

    public function testPlainJoinConcatenatesAndNormalises(): void {
        $plan = self::plan(['clips' => [['file' => 0], ['file' => 1, 'start' => 1, 'end' => 4]], 'size' => ['width' => 1080, 'height' => 1920]], [self::VIDEO, self::SILENT]);
        $graph = self::graphOf($plan);

        self::assertSame(8.0, $plan->seconds);
        self::assertSame([1080, 1920], [$plan->width, $plan->height]);
        self::assertStringContainsString('[0:v:0]trim=start=0', $graph);
        self::assertStringContainsString('[1:v:0]trim=start=1:end=4', $graph);
        self::assertStringContainsString('scale=1080:1920:force_original_aspect_ratio=decrease:flags=lanczos,pad=1080:1920:(ow-iw)/2:(oh-ih)/2:color=black', $graph);
        self::assertStringContainsString('fps=30', $graph);
        self::assertStringContainsString('anullsrc=r=48000:cl=stereo', $graph, 'a clip without sound gives silence');
        self::assertStringContainsString('concat=n=2:v=1:a=1', $graph);
        self::assertContains('libx264', $plan->args);
        self::assertSame(self::DIR . '/out.mp4', array_slice($plan->args, -1)[0] ?? null);
        $at = array_search('-i', $plan->args, true);
        self::assertIsInt($at);
        self::assertSame(['-protocol_whitelist', 'file', '-i', self::DIR . '/in0'], array_slice($plan->args, $at - 2, 4));
    }

    public function testTransitionsChainWithOffsets(): void {
        $plan = self::plan(['clips' => [['file' => 0], ['file' => 0], ['file' => 0]], 'transition' => ['type' => 'fade', 'seconds' => 0.5]], [self::VIDEO]);
        $graph = self::graphOf($plan);

        self::assertSame(14.0, $plan->seconds);
        self::assertStringContainsString('xfade=transition=fade:duration=0.5:offset=4.5', $graph);
        self::assertStringContainsString('xfade=transition=fade:duration=0.5:offset=9', $graph);
        self::assertStringContainsString('acrossfade=d=0.5', $graph);
        self::assertSame([720, 1280], [$plan->width, $plan->height], 'without a size: the first clip');
    }

    public function testSpeedChangesLengthAndPitchStays(): void {
        $plan = self::plan(['clips' => [['file' => 0, 'speed' => 4], ['file' => 0, 'speed' => 0.25, 'end' => 1]]], [self::VIDEO]);
        $graph = self::graphOf($plan);

        self::assertSame(5.25, $plan->seconds);
        self::assertStringContainsString('setpts=PTS/4', $graph);
        self::assertStringContainsString('atempo=2,atempo=2', $graph);
        self::assertStringContainsString('atempo=0.5,atempo=0.5', $graph);
    }

    public function testColourTextsAndMusic(): void {
        $plan = self::plan([
            'clips' => [['file' => 0, 'color' => ['saturation' => 1.3]]],
            'color' => ['brightness' => 0.1],
            'clip_volume' => 0.5,
            'audio' => [['file' => 1, 'volume' => 0.3, 'at' => 1, 'loop' => true, 'fade_in' => 0.5, 'fade_out' => 1]],
            'texts' => [['text' => "it's 100% : done", 'start' => 1, 'end' => 3, 'position' => 'top']],
        ], [self::VIDEO, self::MUSIC]);
        $graph = self::graphOf($plan);

        self::assertStringContainsString('eq=brightness=0:contrast=1:saturation=1.3:gamma=1', $graph);
        self::assertStringContainsString('eq=brightness=0.1:contrast=1:saturation=1:gamma=1', $graph);
        self::assertStringContainsString("drawtext=fontfile=/fonts/DejaVuSans-Bold.ttf:textfile=/tmp/work/text0.txt:expansion=none", $graph);
        self::assertStringContainsString("enable='between(t,1,3)'", $graph);
        self::assertStringNotContainsString('100%', $graph, 'the text goes by a file, never into the graph');
        self::assertSame("it's 100% : done", $plan->files[self::DIR . '/text0.txt']);
        self::assertStringContainsString('volume=0.5', $graph);
        self::assertStringContainsString('atrim=start=0:end=4', $graph, 'the music lasts to the end of the result');
        self::assertStringContainsString('afade=t=out:st=3:d=1', $graph);
        self::assertStringContainsString('adelay=1000:all=1', $graph);
        self::assertStringContainsString('amix=inputs=2:duration=first:normalize=0', $graph);
        self::assertContains('-stream_loop', $plan->args, 'a looped track is its own input');
    }

    public function testSubtitlesFromCuesAreWrittenAsSrt(): void {
        $plan = self::plan(['clips' => [['file' => 0]], 'size' => ['width' => 1080, 'height' => 1920], 'subtitles' => ['cues' => [['start' => 0, 'end' => 1.5, 'text' => 'Привет'], ['start' => 62, 'end' => 63, 'text' => 'Пока']]]], [self::VIDEO]);
        $graph = self::graphOf($plan);

        self::assertSame("1\n00:00:00,000 --> 00:00:01,500\nПривет\n\n2\n00:01:02,000 --> 00:01:03,000\nПока\n", $plan->files[self::DIR . '/subs.srt']);
        self::assertStringContainsString("subtitles=filename=/tmp/work/subs.srt:force_style='FontName=DejaVu Sans,FontSize=7", $graph);
    }

    /**
     * spec: services/media-video/BRIEF.md#монтаж — a look of subtitles of cues: a font, bold, an outline of its colour
     * and width, a shadow
     */
    public function testCuesTakeAFontAnOutlineAndAShadow(): void {
        $graph = self::graphOf(self::plan(['clips' => [['file' => 0]], 'size' => ['width' => 1080, 'height' => 1920], 'subtitles' => [
            'cues' => [['start' => 0, 'end' => 1, 'text' => 'Hi']], 'font' => 'Baloo 2', 'fonts' => [1], 'bold' => true,
            'color' => 'yellow', 'border' => 5, 'border_color' => '#3A2A20', 'shadow' => 2,
        ]], [self::VIDEO, self::FONT]));

        self::assertStringContainsString("subtitles=filename=/tmp/work/subs.srt:fontsdir=/tmp/work/fonts:force_style='FontName=Baloo 2,", $graph);
        self::assertStringContainsString(',Bold=-1,', $graph);
        self::assertStringContainsString('PrimaryColour=&H0000FFFF,OutlineColour=&H00202A3A,BorderStyle=1,Outline=5,Shadow=2', $graph);
    }

    /** spec: services/media-video/BRIEF.md#монтаж — a file of ASS keeps its own styles: nothing is forced over them */
    public function testAnAssFileKeepsItsOwnLook(): void {
        $plan = (new Graph('/fonts/DejaVuSans-Bold.ttf'))->build(
            Recipe::parse(['clips' => [['file' => 0]], 'subtitles' => ['file' => 1, 'fonts' => [2], 'color' => 'red']], 3),
            [self::VIDEO, self::FONT, self::FONT], self::DIR, [1],
        );
        $graph = self::graphOf($plan);

        self::assertStringContainsString('subtitles=filename=/tmp/work/in1:fontsdir=/tmp/work/fonts', $graph);
        self::assertStringNotContainsString('force_style', $graph);
    }

    public function testUpscaleCropAndStretch(): void {
        $crop = self::graphOf(self::plan(['clips' => [['file' => 0]], 'size' => ['width' => 1920, 'height' => 1080, 'fit' => 'crop']], [self::VIDEO]));
        $stretch = self::graphOf(self::plan(['clips' => [['file' => 0]], 'size' => ['width' => 1920, 'height' => 1080, 'fit' => 'stretch']], [self::VIDEO]));

        self::assertStringContainsString('scale=1920:1080:force_original_aspect_ratio=increase:flags=lanczos,crop=1920:1080', $crop);
        self::assertStringContainsString('scale=1920:1080:flags=lanczos,setsar=1', $stretch);
    }

    public function testInputsThatDoNotFitAreRefused(): void {
        $cases = [
            [['clips' => [['file' => 0]]], [self::MUSIC], 'video'],
            [['clips' => [['file' => 0]], 'audio' => [['file' => 0]]], [self::SILENT], 'sound'],
            [['clips' => [['file' => 0, 'start' => 7]]], [self::VIDEO], 'start'],
            [['clips' => [['file' => 0, 'end' => 0.3], ['file' => 0]], 'transition' => ['type' => 'fade', 'seconds' => 0.5]], [self::VIDEO], 'transition'],
            [['clips' => array_fill(0, 3, ['file' => 0, 'speed' => 0.25])], [['seconds' => 60.0] + self::VIDEO], '600'],
        ];
        foreach ($cases as [$data, $inputs, $word]) {
            try {
                self::plan($data, $inputs);
                self::fail('accepted: ' . $word);
            } catch (RecipeException $e) {
                self::assertStringContainsString($word, $e->getMessage());
            }
        }
    }
}
