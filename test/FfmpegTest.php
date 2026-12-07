<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Test;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Process\Process;
use Mercurius\MediaVideo\Edit\Recipe;
use Mercurius\MediaVideo\Edit\RecipeException;
use Mercurius\MediaVideo\Ffmpeg;
use Mercurius\MediaVideo\MediaException;

/**
 * Runs against a real ffmpeg; skipped where there is none (CI keeps to the HTTP side, the Docker image runs these).
 */
final class FfmpegTest extends AsyncTestCase {
    protected function setUp(): void {
        parent::setUp();
        if (!self::hasFfmpeg()) {
            self::markTestSkipped('ffmpeg is not installed');
        }
    }

    public function testFramesAndSoundOfAClip(): void {
        $parts = (new Ffmpeg())->frames(self::clip(), 4);
        self::assertGreaterThan(1.5, $parts->seconds);
        self::assertNotEmpty($parts->frames);
        self::assertLessThanOrEqual(4, count($parts->frames));
        self::assertStringStartsWith("\xFF\xD8", $parts->frames[0]);
        self::assertNotNull($parts->audio);
    }

    public function testAudioConversion(): void {
        $wav = (new Ffmpeg())->audio(self::clip(), 'wav');
        self::assertStringStartsWith('RIFF', $wav);
    }

    public function testNotAVideo(): void {
        $this->expectException(MediaException::class);
        (new Ffmpeg())->frames('plain text, not a video', 2);
    }

    public function testAPlaylistDoesNotMakeFfmpegGoToTheNetwork(): void {
        // a server on the loopback: a playlist names it, ffmpeg must not connect
        $server = \Amp\Socket\listen('127.0.0.1:0');
        $address = $server->getAddress();
        self::assertInstanceOf(\Amp\Socket\InternetAddress::class, $address);
        $came = false;
        \Amp\async(static function () use ($server, &$came): void {
            if ($server->accept() !== null) {
                $came = true;
            }
        })->ignore();
        $playlist = "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXTINF:1,\nhttp://127.0.0.1:" . $address->getPort() . "/part.ts\n#EXT-X-ENDLIST\n";
        try {
            (new Ffmpeg())->audio($playlist, 'wav');
        } catch (MediaException) {
            // nothing to read: that is the point
        }
        \Amp\delay(0.2);
        $server->close();
        self::assertFalse($came, 'ffmpeg reads files only');
    }

    public function testUnknownFormat(): void {
        $this->expectException(MediaException::class);
        (new Ffmpeg())->audio('x', 'exe');
    }

    public function testProbeNamesTheStreams(): void {
        $dir = self::folder();
        file_put_contents("$dir/in0", self::clip());
        $info = (new Ffmpeg())->probe("$dir/in0");
        self::assertSame([320, 240, 'h264'], [$info['width'], $info['height'], $info['video']]);
        self::assertNotNull($info['audio']);
        self::assertEqualsWithDelta(2.0, $info['seconds'], 0.2);
        self::assertEqualsWithDelta(10.0, $info['fps'], 0.01);
    }

    /** Everything of an edit at once: clips of other sizes, speed, a transition, colour, music, a text with Cyrillic, cues. */
    public function testEditMakesOneVideoOfEverything(): void {
        $dir = self::folder();
        file_put_contents("$dir/in0", self::clip());
        file_put_contents("$dir/in1", self::clip('640x360', false));
        $music = sys_get_temp_dir() . '/media-video-music-' . bin2hex(random_bytes(4)) . '.m4a';
        self::assertSame(0, Process::start(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=220:duration=1', $music])->join());
        rename($music, "$dir/in2");
        $recipe = Recipe::parse([
            'clips' => [['file' => 0, 'speed' => 2], ['file' => 1, 'start' => 0.5, 'color' => ['saturation' => 1.5]], ['file' => 0, 'end' => 1, 'mute' => true]],
            'transition' => ['type' => 'fade', 'seconds' => 0.25],
            'size' => ['width' => 360, 'height' => 640],
            'audio' => [['file' => 2, 'volume' => 0.3, 'loop' => true, 'fade_out' => 0.5]],
            'texts' => [['text' => "Агент Смит: 100% 'готово'", 'end' => 1, 'position' => 'top', 'size' => 24, 'box' => true]],
            'subtitles' => ['cues' => [['start' => 0.2, 'end' => 1.5, 'text' => 'Привет']], 'size' => 20],
        ], 3);

        $plan = (new Ffmpeg())->edit($recipe, $dir, 3);

        // 1 + 1.5 + 1 − 2 × 0.25
        self::assertEqualsWithDelta(3.0, $plan->seconds, 0.01);
        $info = (new Ffmpeg())->probe("$dir/out.mp4");
        self::assertSame([360, 640, 'h264', 'aac'], [$info['width'], $info['height'], $info['video'], $info['audio']]);
        self::assertEqualsWithDelta(3.0, $info['seconds'], 0.15);
    }

    /**
     * spec: services/media-video/BRIEF.md#монтаж — an ASS file is drawn by its own style with a font of the request:
     * the font file goes to its own folder, the inputs are not read as fonts
     */
    public function testAnAssFileIsDrawnWithItsOwnStyleAndTheFontOfTheRequest(): void {
        $dir = self::folder();
        // a black clip: any yellow on it is the subtitles
        self::assertSame(0, Process::start(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=black:size=320x240:duration=2:rate=10', '-pix_fmt', 'yuv420p', '-f', 'mp4', "$dir/in0"])->join());
        file_put_contents("$dir/in1", "[Script Info]\nScriptType: v4.00+\nPlayResX: 320\nPlayResY: 240\n\n[V4+ Styles]\n"
            . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            . "Style: Kids,DejaVu Sans,40,&H0000FFFF,&H000000FF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,1,4,0,5,10,10,10,1\n\n[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:00.00,0:00:02.00,Kids,,0,0,0,,HELLO\n");
        copy('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', "$dir/in2");

        $plan = (new Ffmpeg())->edit(Recipe::parse(['clips' => [['file' => 0]], 'subtitles' => ['file' => 1, 'fonts' => [2]]], 3), $dir, 3);

        self::assertNotContains('force_style', $plan->args);
        self::assertStringNotContainsString('force_style', implode(' ', $plan->args));
        self::assertFileExists("$dir/fonts/in2");
        $frame = "$dir/frame.ppm";
        self::assertSame(0, Process::start(['ffmpeg', '-v', 'error', '-y', '-ss', '1', '-i', "$dir/out.mp4", '-frames:v', '1', '-vf', 'crop=240:80:40:80', '-f', 'rawvideo', '-pix_fmt', 'rgb24', $frame])->join());
        $pixels = (string) file_get_contents($frame);
        // the middle of the frame holds the yellow letters of the ASS style: much red and green, little blue
        $yellow = 0;
        for ($i = 0; $i + 2 < strlen($pixels); $i += 3) {
            $yellow += ord($pixels[$i]) > 150 && ord($pixels[$i + 1]) > 150 && ord($pixels[$i + 2]) < 110 ? 1 : 0;
        }
        self::assertGreaterThan(0, $yellow, 'the yellow of the ASS style is drawn');
    }

    public function testEditOfAFileWithoutVideoIsARecipeError(): void {
        $dir = self::folder();
        file_put_contents("$dir/in0", 'not a video at all');
        $this->expectException(RecipeException::class);
        (new Ffmpeg())->edit(Recipe::parse(['clips' => [['file' => 0]]], 1), $dir, 1);
    }

    private static function folder(): string {
        $dir = sys_get_temp_dir() . '/media-video-test-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        return $dir;
    }

    private static function hasFfmpeg(): bool {
        try {
            return Process::start(['ffmpeg', '-version'])->join() === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A two-second test clip with a tone, made by ffmpeg itself. */
    private static function clip(string $size = '320x240', bool $sound = true): string {
        $file = sys_get_temp_dir() . '/media-video-clip-' . bin2hex(random_bytes(4)) . '.mp4';
        $process = Process::start(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "testsrc=duration=2:size=$size:rate=10",
            ...($sound ? ['-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-shortest'] : []), '-pix_fmt', 'yuv420p', $file]);
        self::assertSame(0, $process->join());
        $bytes = (string) file_get_contents($file);
        unlink($file);
        return $bytes;
    }
}
