<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo;

use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Future;
use Mercurius\MediaVideo\Edit\EditPlan;
use Mercurius\MediaVideo\Edit\Graph;
use Mercurius\MediaVideo\Edit\Recipe;

use function Amp\ByteStream\buffer;
use function Amp\File\createDirectoryRecursively;
use function Amp\File\deleteDirectory;
use function Amp\File\deleteFile;
use function Amp\File\exists;
use function Amp\File\listFiles;
use function Amp\File\read;
use function Amp\File\write;

/**
 * ffmpeg and ffprobe as child processes: arguments as a list (no shell), two threads (a host may limit processes and
 * ffmpeg on many cores opens dozens), a time limit; every request in its own temporary folder, removed afterwards.
 * Inputs are read with `-protocol_whitelist file`: a playlist inside a file cannot make ffmpeg go to the network.
 */
final class Ffmpeg implements Transcoder {
    public const FORMATS = ['mp3' => ['libmp3lame', 'mp3'], 'wav' => ['pcm_s16le', 'wav'], 'ogg' => ['libopus', 'ogg'], 'm4a' => ['aac', 'mp4']];

    public function __construct(
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly string $ffprobe = 'ffprobe',
        private readonly float $timeout = 120.0,
        private readonly ?string $tmp = null,
        private readonly string $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
    ) {}

    public function frames(string $video, int $count): VideoParts {
        $count = max(1, min(32, $count));
        return $this->inFolder(function (string $dir) use ($video, $count): VideoParts {
            $input = $dir . '/input';
            write($input, $video);
            $seconds = $this->seconds($input);
            $this->run([$this->ffmpeg, '-nostdin', '-v', 'error', '-threads', '2', '-filter_threads', '1', '-y', '-protocol_whitelist', 'file', '-i', $input,
                '-vf', sprintf('fps=%d/%d,scale=768:-2', $count, max(1, (int) ceil($seconds))), '-frames:v', (string) $count, $dir . '/frame-%02d.jpg']);
            $frames = [];
            $names = listFiles($dir);
            sort($names);
            foreach ($names as $name) {
                if (str_starts_with($name, 'frame-')) {
                    $frames[] = read($dir . '/' . $name);
                }
            }
            if ($frames === []) {
                throw new MediaException('no frames: not a video ffmpeg reads');
            }
            $audio = null;
            try {
                $this->run([$this->ffmpeg, '-nostdin', '-v', 'error', '-threads', '2', '-y', '-protocol_whitelist', 'file', '-i', $input, '-vn', '-ac', '1', '-ar', '16000', '-b:a', '48k', '-f', 'mp4', $dir . '/audio.m4a']);
                $audio = exists($dir . '/audio.m4a') ? read($dir . '/audio.m4a') : null;
            } catch (MediaException) {
                // a video without sound
            }
            return new VideoParts($seconds, $frames, $audio === '' ? null : $audio);
        });
    }

    public function audio(string $input, string $format): string {
        [$codec, $container] = self::FORMATS[$format] ?? throw new MediaException('format is one of: ' . implode(', ', array_keys(self::FORMATS)));
        return $this->inFolder(function (string $dir) use ($input, $codec, $container): string {
            write($dir . '/input', $input);
            $this->run([$this->ffmpeg, '-nostdin', '-v', 'error', '-threads', '2', '-y', '-protocol_whitelist', 'file', '-i', $dir . '/input', '-vn', '-ac', '1', '-ar', '16000', '-c:a', $codec, '-f', $container, $dir . '/output']);
            return read($dir . '/output');
        });
    }

    public function probe(string $file): array {
        $out = $this->run([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file',
            '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height,avg_frame_rate', '-of', 'json', $file]);
        /** @var mixed $data */
        $data = json_decode($out, true);
        if (!is_array($data)) {
            throw new MediaException('ffprobe did not read the file');
        }
        $size = @filesize($file);
        $info = ['seconds' => 0.0, 'width' => 0, 'height' => 0, 'fps' => 0.0, 'video' => null, 'audio' => null, 'bytes' => $size === false ? 0 : $size];
        /** @var mixed $format */
        $format = $data['format'] ?? null;
        /** @var mixed $duration */
        $duration = is_array($format) ? ($format['duration'] ?? null) : null;
        $info['seconds'] = is_numeric($duration) ? max(0.0, (float) $duration) : 0.0;
        /** @var mixed $streams */
        $streams = $data['streams'] ?? null;
        /** @var mixed $stream */
        foreach (is_array($streams) ? $streams : [] as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = self::field($stream, 'codec_type');
            $codec = self::field($stream, 'codec_name') ?? 'unknown';
            if ($type === 'video' && $info['video'] === null) {
                $info['video'] = $codec;
                $info['width'] = (int) self::field($stream, 'width');
                $info['height'] = (int) self::field($stream, 'height');
                $rate = explode('/', self::field($stream, 'avg_frame_rate') ?? '');
                $info['fps'] = count($rate) === 2 && (float) $rate[1] > 0 ? round((float) $rate[0] / (float) $rate[1], 3) : 0.0;
            } elseif ($type === 'audio' && $info['audio'] === null) {
                $info['audio'] = $codec;
            }
        }
        return $info;
    }

    /**
     * A scalar of ffprobe's JSON as text; null when there is none.
     *
     * @param array<array-key, mixed> $object
     */
    private static function field(array $object, string $key): ?string {
        /** @var mixed $value */
        $value = $object[$key] ?? null;
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    public function edit(Recipe $recipe, string $dir, int $files): EditPlan {
        $inputs = [];
        for ($k = 0; $k < $files; $k++) {
            try {
                $info = $this->probe("$dir/in$k");
            } catch (MediaException) {
                // a subtitles file or something ffprobe does not read: no picture, no sound
                $info = ['seconds' => 0.0, 'width' => 0, 'height' => 0, 'video' => null, 'audio' => null];
            }
            $inputs[] = ['seconds' => $info['seconds'], 'width' => $info['width'], 'height' => $info['height'], 'video' => $info['video'] !== null, 'audio' => $info['audio'] !== null];
        }
        $ass = [];
        $subtitles = $recipe->subtitles;
        if ($subtitles !== null) {
            if ($subtitles['file'] !== null && self::isAss("$dir/in{$subtitles['file']}")) {
                $ass[] = $subtitles['file'];
            }
            if ($subtitles['fonts'] !== [] && !is_dir("$dir/fonts") && !@mkdir("$dir/fonts", 0700)) {
                throw new MediaException('no folder for the fonts');
            }
            foreach ($subtitles['fonts'] as $font) {
                if (!@rename("$dir/in$font", "$dir/fonts/in$font")) {
                    throw new MediaException('a font file was not put in place');
                }
            }
        }
        $plan = (new Graph($this->font))->build($recipe, $inputs, $dir, $ass);
        foreach ($plan->files as $path => $content) {
            write($path, $content);
        }
        $this->run([$this->ffmpeg, ...$plan->args]);
        if (!exists("$dir/out.mp4")) {
            throw new MediaException('ffmpeg made no file');
        }
        return $plan;
    }

    /** A file of ASS (or SSA) by its first section, a byte order mark allowed. */
    private static function isAss(string $file): bool {
        $head = @file_get_contents($file, false, null, 0, 256);
        return is_string($head) && stripos(ltrim($head, "\xEF\xBB\xBF \t\r\n"), '[Script Info]') === 0;
    }

    /** The length of the media in seconds; 1 when ffprobe cannot tell. */
    private function seconds(string $input): float {
        try {
            $out = $this->run([$this->ffprobe, '-v', 'error', '-protocol_whitelist', 'file', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $input]);
        } catch (MediaException) {
            return 1.0;
        }
        $seconds = (float) trim($out);
        return $seconds > 0 ? $seconds : 1.0;
    }

    /**
     * @template T
     * @param \Closure(string): T $work
     * @return T
     */
    private function inFolder(\Closure $work): mixed {
        $dir = rtrim($this->tmp ?? sys_get_temp_dir(), '/\\') . '/media-video-' . bin2hex(random_bytes(8));
        createDirectoryRecursively($dir, 0700);
        try {
            return $work($dir);
        } finally {
            foreach (listFiles($dir) as $name) {
                deleteFile($dir . '/' . $name);
            }
            deleteDirectory($dir);
        }
    }

    /**
     * What a background read gave; a Future of a first-class callable loses its type for the analysers.
     * @param Future<mixed> $future
     */
    private static function text(Future $future): string {
        /** @var mixed $value */
        $value = $future->await();
        return is_string($value) ? $value : '';
    }

    private static function read(ReadableStream $stream, Cancellation $cancellation): string {
        return buffer($stream, $cancellation);
    }

    /**
     * @param list<string> $command
     * @return string what it printed
     */
    private function run(array $command): string {
        $process = Process::start($command);
        $cancellation = new TimeoutCancellation($this->timeout);
        try {
            $stderr = \Amp\async(self::read(...), $process->getStderr(), $cancellation);
            $out = self::read($process->getStdout(), $cancellation);
            $code = $process->join($cancellation);
            $err = self::text($stderr);
        } catch (CancelledException) {
            $process->kill();
            throw new MediaException(sprintf('ffmpeg took longer than %d s', (int) $this->timeout));
        }
        if ($code !== 0) {
            throw new MediaException(self::failure($code, $err));
        }
        return $out;
    }

    /**
     * Why ffmpeg failed, in words a caller can act on: a process killed with nothing said (SIGKILL, exit 137) is the
     * memory limit of the container — the kernel kills ffmpeg when an edit holds too many frames at once.
     *
     * spec: services/media-video/BRIEF.md#безопасность-и-пределы
     *
     * @internal
     */
    public static function failure(int $code, string $stderr): string {
        $said = trim($stderr);
        if ($said !== '') {
            return mb_substr($said, 0, 300);
        }
        return $code === 137 || $code === -9 || $code === 9
            ? 'ffmpeg ran out of memory and was killed: fewer clips at once, a smaller frame, or more memory for the module (MEDIA_VIDEO_MEMORY)'
            : sprintf('ffmpeg failed with exit code %d', $code);
    }
}
