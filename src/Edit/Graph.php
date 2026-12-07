<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Edit;

/**
 * The ffmpeg run of an edit, built from a checked recipe and what ffprobe said about the inputs. Every clip is brought
 * to one frame size, rate, pixel format and 48 kHz stereo before the join, so `concat` and `xfade` accept them; texts
 * reach drawtext by file with expansion off, cues become an SRT file — nothing the user wrote is parsed by ffmpeg.
 *
 * spec: services/media-video/BRIEF.md#монтаж
 * ref: references/hermes-agent/skills/creative/manim-video/references/rendering.md@e96221f:L39-L67 — склейка, озвучка
 *   и музыка через `amix`; вместо concat-демультиплексора с `-c copy` — граф фильтров: ролики разных размеров, частот
 *   и кодеков приводятся к одному виду, музыка смешивается без нормировки, чтобы голос роликов не тише.
 */
final class Graph {
    public const MAX_SECONDS = 600.0;

    public function __construct(private readonly string $fontFile) {}

    /**
     * @param list<array{seconds: float, width: int, height: int, video: bool, audio: bool}> $inputs by file number
     * @param list<int> $ass the files that are ASS: their styles are their own, nothing is forced over them
     * @throws RecipeException a clip or a track that does not fit its file, a result longer than 600 s
     */
    public function build(Recipe $recipe, array $inputs, string $dir, array $ass = []): EditPlan {
        $args = ['-nostdin', '-v', 'error', '-y', '-filter_complex_threads', '2'];
        $index = [];
        $next = 0;
        $input = function (int $file, bool $loop) use (&$args, &$index, &$next, $dir): int {
            $key = $file . ($loop ? 'l' : '');
            if (!isset($index[$key])) {
                array_push($args, ...($loop ? ['-stream_loop', '-1'] : []));
                array_push($args, '-threads', '2', '-protocol_whitelist', 'file', '-i', "$dir/in$file");
                $index[$key] = $next++;
            }
            return $index[$key];
        };

        [$width, $height] = $this->frame($recipe, $inputs);
        $graph = [];
        $lengths = [];
        foreach ($recipe->clips as $i => $clip) {
            $info = $inputs[$clip['file']] ?? null;
            if ($info === null || !$info['video']) {
                throw new RecipeException(sprintf('clips[%d]: file %d has no video', $i, $clip['file']));
            }
            if ($clip['start'] >= $info['seconds']) {
                throw new RecipeException(sprintf('clips[%d].start is past the end of file %d (%s s)', $i, $clip['file'], self::n($info['seconds'])));
            }
            $end = $clip['end'] !== null && $clip['end'] < $info['seconds'] ? $clip['end'] : null;
            $length = (($end ?? $info['seconds']) - $clip['start']) / $clip['speed'];
            $lengths[] = $length;
            $k = $input($clip['file'], false);
            $trim = 'start=' . self::n($clip['start']) . ($end !== null ? ':end=' . self::n($end) : '');

            $video = ["[$k:v:0]trim=$trim", 'setpts=PTS-STARTPTS'];
            if ($clip['speed'] !== 1.0) {
                $video[] = 'setpts=PTS/' . self::n($clip['speed']);
            }
            $video[] = $this->fit($recipe->size['fit'] ?? 'pad', $width, $height);
            $video[] = 'setsar=1';
            $video[] = 'fps=' . $recipe->fps;
            $video[] = 'format=yuv420p';
            if ($clip['color'] !== null) {
                $video[] = self::eq($clip['color']);
            }
            $graph[] = implode(',', $video) . "[v$i]";

            $audio = $info['audio'] && !$clip['mute']
                ? ["[$k:a:0]atrim=$trim", 'asetpts=PTS-STARTPTS', ...self::tempo($clip['speed'])]
                : ['anullsrc=r=48000:cl=stereo'];
            $audio[] = 'aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo';
            $audio[] = 'apad';
            $audio[] = 'atrim=end=' . self::n($length);
            $graph[] = implode(',', $audio) . "[a$i]";
        }

        $seconds = $this->join($recipe, $lengths, $graph);
        if ($seconds > self::MAX_SECONDS) {
            throw new RecipeException(sprintf('the result is %s s, longer than 600 s', self::n($seconds)));
        }

        $files = [];
        $after = [];
        if ($recipe->color !== null) {
            $after[] = self::eq($recipe->color);
        }
        if ($recipe->subtitles !== null) {
            $subtitles = $recipe->subtitles;
            $path = $subtitles['file'] !== null ? "$dir/in{$subtitles['file']}" : "$dir/subs.srt";
            if ($subtitles['file'] === null) {
                $files[$path] = self::srt($subtitles['cues']);
            }
            // spec: services/media-video/BRIEF.md#монтаж — fonts of the request lie in their own folder: libass reads
            //       every file of fontsdir whole, the inputs are not there
            $fontsdir = $subtitles['fonts'] === [] ? '' : ":fontsdir=$dir/fonts";
            $after[] = $subtitles['file'] !== null && in_array($subtitles['file'], $ass, true)
                ? sprintf('subtitles=filename=%s%s', $path, $fontsdir)
                : sprintf("subtitles=filename=%s%s:force_style='%s'", $path, $fontsdir, self::style($subtitles, $height));
        }
        foreach ($recipe->texts as $t => $text) {
            $path = "$dir/text$t.txt";
            $files[$path] = $text['text'];
            $after[] = $this->drawtext($text, $path, $height, $seconds);
        }
        $graph[] = '[vj]' . ($after === [] ? 'null' : implode(',', $after)) . '[vout]';

        $mix = $recipe->clipVolume !== 1.0 ? 'volume=' . self::n($recipe->clipVolume) : 'anull';
        $tracks = [];
        foreach ($recipe->audio as $j => $track) {
            $info = $inputs[$track['file']] ?? null;
            if ($info === null || !$info['audio']) {
                throw new RecipeException(sprintf('audio[%d]: file %d has no sound', $j, $track['file']));
            }
            if ($track['start'] >= $info['seconds']) {
                throw new RecipeException(sprintf('audio[%d].start is past the end of file %d (%s s)', $j, $track['file'], self::n($info['seconds'])));
            }
            if ($track['at'] >= $seconds) {
                throw new RecipeException(sprintf('audio[%d].at is past the end of the result (%s s)', $j, self::n($seconds)));
            }
            $room = $seconds - $track['at'];
            $length = $track['loop'] ? $room : min(min($track['end'] ?? $info['seconds'], $info['seconds']) - $track['start'], $room);
            $k = $input($track['file'], $track['loop']);
            $chain = ["[$k:a:0]atrim=start=" . self::n($track['start']) . ':end=' . self::n($track['start'] + $length), 'asetpts=PTS-STARTPTS',
                'aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo'];
            if ($track['volume'] !== 1.0) {
                $chain[] = 'volume=' . self::n($track['volume']);
            }
            if ($track['fade_in'] > 0) {
                $chain[] = 'afade=t=in:st=0:d=' . self::n(min($track['fade_in'], $length));
            }
            if ($track['fade_out'] > 0) {
                $fade = min($track['fade_out'], $length);
                $chain[] = 'afade=t=out:st=' . self::n($length - $fade) . ':d=' . self::n($fade);
            }
            if ($track['at'] > 0) {
                $chain[] = 'adelay=' . (int) round($track['at'] * 1000.0) . ':all=1';
            }
            $graph[] = implode(',', $chain) . "[t$j]";
            $tracks[] = "[t$j]";
        }
        if ($tracks === []) {
            $graph[] = "[aj]$mix" . '[aout]';
        } else {
            $graph[] = "[aj]$mix" . '[ac]';
            $graph[] = '[ac]' . implode('', $tracks) . 'amix=inputs=' . (count($tracks) + 1) . ':duration=first:normalize=0[aout]';
        }

        array_push($args,
            '-filter_complex', implode(';', $graph),
            '-map', '[vout]', '-map', '[aout]',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', (string) $recipe->crf, '-pix_fmt', 'yuv420p', '-threads', '2',
            '-c:a', 'aac', '-b:a', '160k', '-ar', '48000', '-ac', '2',
            '-t', self::n($seconds), '-movflags', '+faststart', "$dir/out.mp4");
        return new EditPlan($args, $files, round($seconds, 3), $width, $height);
    }

    /**
     * The frame of the result: the recipe's size, or the first clip's, made even for yuv420p.
     *
     * @param list<array{seconds: float, width: int, height: int, video: bool, audio: bool}> $inputs
     * @return array{int, int}
     */
    private function frame(Recipe $recipe, array $inputs): array {
        if ($recipe->size !== null) {
            return [$recipe->size['width'], $recipe->size['height']];
        }
        $first = $inputs[$recipe->clips[0]['file']] ?? null;
        $width = $first['width'] ?? 0;
        $height = $first['height'] ?? 0;
        if ($width < 16 || $height < 16) {
            return [1280, 720];
        }
        $scale = (float) min(1.0, sqrt(Recipe::MAX_PIXELS / ($width * $height)), Recipe::MAX_SIDE / max($width, $height));
        return [max(16, 2 * (int) floor((float) $width * $scale / 2.0)), max(16, 2 * (int) floor((float) $height * $scale / 2.0))];
    }

    private function fit(string $fit, int $width, int $height): string {
        return match ($fit) {
            'crop' => "scale=$width:$height:force_original_aspect_ratio=increase:flags=lanczos,crop=$width:$height",
            'stretch' => "scale=$width:$height:flags=lanczos",
            default => "scale=$width:$height:force_original_aspect_ratio=decrease:flags=lanczos,pad=$width:$height:(ow-iw)/2:(oh-ih)/2:color=black",
        };
    }

    /**
     * Joins the clips into [vj] and [aj]: end to end, or with a transition of the same length for picture and sound.
     *
     * @param list<float> $lengths
     * @param list<string> $graph
     * @return float the length of the result
     */
    private function join(Recipe $recipe, array $lengths, array &$graph): float {
        $count = count($lengths);
        if ($recipe->transition === null || $count === 1) {
            $pairs = '';
            for ($i = 0; $i < $count; $i++) {
                $pairs .= "[v$i][a$i]";
            }
            $graph[] = $pairs . "concat=n=$count:v=1:a=1[vj][aj]";
            return array_sum($lengths);
        }
        $d = $recipe->transition['seconds'];
        foreach ($lengths as $i => $length) {
            if ($length <= $d) {
                throw new RecipeException(sprintf('clips[%d] lasts %s s, not longer than the transition (%s s)', $i, self::n($length), self::n($d)));
            }
        }
        $video = '[v0]';
        $audio = '[a0]';
        $sum = $lengths[0];
        for ($i = 1; $i < $count; $i++) {
            $last = $i === $count - 1;
            $offset = $sum - (float) $i * $d;
            $toVideo = $last ? '[vj]' : "[x$i]";
            $toAudio = $last ? '[aj]' : "[y$i]";
            $graph[] = "$video" . "[v$i]xfade=transition={$recipe->transition['type']}:duration=" . self::n($d) . ':offset=' . self::n($offset) . $toVideo;
            $graph[] = "$audio" . "[a$i]acrossfade=d=" . self::n($d) . $toAudio;
            $video = $toVideo;
            $audio = $toAudio;
            $sum += $lengths[$i];
        }
        return $sum - (float) ($count - 1) * $d;
    }

    /**
     * atempo keeps the pitch; one filter takes 0.5 to 2, so faster and slower go by a chain.
     *
     * @return list<string>
     */
    private static function tempo(float $speed): array {
        $chain = [];
        while ($speed > 2.0) {
            $chain[] = 'atempo=2';
            $speed /= 2.0;
        }
        while ($speed < 0.5) {
            $chain[] = 'atempo=0.5';
            $speed *= 2.0;
        }
        if (abs($speed - 1.0) > 1e-9) {
            $chain[] = 'atempo=' . self::n($speed);
        }
        return $chain;
    }

    /** @param array{brightness: float, contrast: float, saturation: float, gamma: float} $c */
    private static function eq(array $c): string {
        return sprintf('eq=brightness=%s:contrast=%s:saturation=%s:gamma=%s', self::n($c['brightness']), self::n($c['contrast']), self::n($c['saturation']), self::n($c['gamma']));
    }

    /** @param array{text: string, start: float, end: ?float, position: string, size: int, color: string, border: int, border_color: string, box: bool} $text */
    private function drawtext(array $text, string $path, int $height, float $seconds): string {
        $margin = (int) round((float) $height * 0.05);
        $x = match ($text['position']) {
            'top-left', 'bottom-left' => (string) $margin,
            'top-right', 'bottom-right' => "w-text_w-$margin",
            default => '(w-text_w)/2',
        };
        $y = match ($text['position']) {
            'top', 'top-left', 'top-right' => (string) $margin,
            'center' => '(h-text_h)/2',
            default => "h-text_h-$margin",
        };
        $parts = [
            'drawtext=fontfile=' . $this->fontFile, "textfile=$path", 'expansion=none',
            'fontsize=' . $text['size'], 'fontcolor=0x' . substr($text['color'], 1),
            'borderw=' . $text['border'], 'bordercolor=0x' . substr($text['border_color'], 1),
        ];
        if ($text['box']) {
            $parts[] = 'box=1';
            $parts[] = 'boxcolor=0x000000@0.5';
            $parts[] = 'boxborderw=' . max(4, intdiv($text['size'], 4));
        }
        $parts[] = "x=$x";
        $parts[] = "y=$y";
        $parts[] = sprintf("enable='between(t,%s,%s)'", self::n($text['start']), self::n($text['end'] ?? $seconds));
        return implode(':', $parts);
    }

    /**
     * The look of subtitles for libass: the size is given in pixels of the result, libass counts in a 288-line frame.
     *
     * @param array{file: ?int, cues: list<array{start: float, end: float, text: string}>, size: int, color: string, position: string, font: string, fonts: list<int>, bold: bool, border: int, border_color: string, shadow: int} $subtitles
     */
    private static function style(array $subtitles, int $height): string {
        $alignment = ['bottom' => 2, 'center' => 5, 'top' => 8][$subtitles['position']] ?? 2;
        return implode(',', [
            'FontName=' . $subtitles['font'],
            'FontSize=' . max(1, (int) round($subtitles['size'] * 288 / $height)),
            'Bold=' . ($subtitles['bold'] ? '-1' : '0'),
            'PrimaryColour=&H00' . self::bgr($subtitles['color']),
            'OutlineColour=&H00' . self::bgr($subtitles['border_color']),
            'BorderStyle=1', 'Outline=' . $subtitles['border'], 'Shadow=' . $subtitles['shadow'],
            "Alignment=$alignment",
            'MarginV=14',
        ]);
    }

    /** #RRGGBB as libass takes it: BBGGRR. */
    private static function bgr(string $color): string {
        return substr($color, 5, 2) . substr($color, 3, 2) . substr($color, 1, 2);
    }

    /** @param list<array{start: float, end: float, text: string}> $cues */
    private static function srt(array $cues): string {
        $out = [];
        foreach ($cues as $i => $cue) {
            // a blank line ends a cue in SRT: lines of the text are kept, empty ones dropped
            $text = implode("\n", array_filter(explode("\n", $cue['text']), static fn (string $line): bool => trim($line) !== ''));
            $out[] = ($i + 1) . "\n" . self::time($cue['start']) . ' --> ' . self::time($cue['end']) . "\n" . $text . "\n";
        }
        return implode("\n", $out);
    }

    private static function time(float $seconds): string {
        $ms = (int) round($seconds * 1000.0);
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    /** A number for the graph: at most three decimals, no trailing zeros. */
    private static function n(float $value): string {
        $text = rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }
}
