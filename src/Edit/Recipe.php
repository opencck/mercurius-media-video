<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Edit;

/**
 * The description of an edit, checked: numbers within bounds, names from lists, plain text. Nothing of it reaches
 * ffmpeg as a filter or an option of its own — the graph is built by the service from these values.
 *
 * spec: services/media-video/BRIEF.md#монтаж
 *
 * @psalm-type Color = array{brightness: float, contrast: float, saturation: float, gamma: float}
 * @psalm-type Clip = array{file: int, start: float, end: ?float, speed: float, mute: bool, color: ?Color}
 * @psalm-type Track = array{file: int, volume: float, at: float, start: float, end: ?float, loop: bool, fade_in: float, fade_out: float}
 * @psalm-type Text = array{text: string, start: float, end: ?float, position: string, size: int, color: string, border: int, border_color: string, box: bool}
 * @psalm-type Cue = array{start: float, end: float, text: string}
 * @psalm-type Subtitles = array{file: ?int, cues: list<Cue>, size: int, color: string, position: string, font: string, fonts: list<int>, bold: bool, border: int, border_color: string, shadow: int}
 */
final class Recipe {
    public const TRANSITIONS = ['fade', 'fadeblack', 'fadewhite', 'dissolve', 'wipeleft', 'wiperight', 'wipeup', 'wipedown', 'slideleft', 'slideright', 'slideup', 'slidedown', 'circleopen', 'circleclose', 'radial', 'smoothleft', 'smoothright', 'zoomin'];
    public const FITS = ['pad', 'crop', 'stretch'];
    public const POSITIONS = ['top', 'center', 'bottom', 'top-left', 'top-right', 'bottom-left', 'bottom-right'];
    public const SUBTITLE_POSITIONS = ['bottom', 'top', 'center'];
    /** colours by name, as #RRGGBB: the only names a colour may have besides a hex value */
    public const COLORS = ['white' => '#FFFFFF', 'black' => '#000000', 'red' => '#FF0000', 'green' => '#00FF00', 'blue' => '#0000FF',
        'yellow' => '#FFFF00', 'cyan' => '#00FFFF', 'magenta' => '#FF00FF', 'orange' => '#FFA500', 'gray' => '#808080', 'pink' => '#FFC0CB', 'purple' => '#800080'];
    public const MAX_FILES = 16;
    public const MAX_CLIPS = 32;
    public const MAX_TRACKS = 8;
    public const MAX_TEXTS = 50;
    public const MAX_CUES = 500;
    public const MAX_TEXT = 500;
    public const MAX_SIDE = 3840;
    public const MAX_FONTS = 4;
    public const DEFAULT_FONT = 'DejaVu Sans';
    public const MAX_PIXELS = 3840 * 2160;

    /**
     * @param list<Clip> $clips
     * @param ?array{type: string, seconds: float} $transition
     * @param ?array{width: int, height: int, fit: string} $size
     * @param ?Color $color
     * @param list<Track> $audio
     * @param list<Text> $texts
     * @param ?Subtitles $subtitles
     */
    private function __construct(
        public readonly array $clips,
        public readonly ?array $transition,
        public readonly ?array $size,
        public readonly int $fps,
        public readonly ?array $color,
        public readonly float $clipVolume,
        public readonly array $audio,
        public readonly array $texts,
        public readonly ?array $subtitles,
        public readonly int $crf,
    ) {}

    /**
     * @param array<array-key, mixed> $data the decoded JSON
     * @param int $files how many files came with it
     * @throws RecipeException what is wrong, by the name of the field
     */
    public static function parse(array $data, int $files): self {
        self::only($data, ['clips', 'transition', 'size', 'fps', 'color', 'clip_volume', 'audio', 'texts', 'subtitles', 'output'], 'recipe');
        $clips = [];
        /** @var mixed $clip */
        foreach (self::list($data, 'clips', 1, self::MAX_CLIPS) as $i => $clip) {
            $clips[] = self::clip($clip, "clips[$i]", $files);
        }
        $transition = null;
        if (($data['transition'] ?? null) !== null) {
            $t = self::object($data['transition'], 'transition');
            self::only($t, ['type', 'seconds'], 'transition');
            $transition = ['type' => self::choice($t, 'type', self::TRANSITIONS, 'fade', 'transition.type'), 'seconds' => self::number($t, 'seconds', 0.05, 3.0, 0.5, 'transition.seconds')];
        }
        $size = null;
        if (($data['size'] ?? null) !== null) {
            $s = self::object($data['size'], 'size');
            self::only($s, ['width', 'height', 'fit'], 'size');
            $width = self::even($s, 'width');
            $height = self::even($s, 'height');
            if ($width * $height > self::MAX_PIXELS) {
                throw new RecipeException(sprintf('size: %dx%d is larger than 3840x2160', $width, $height));
            }
            $size = ['width' => $width, 'height' => $height, 'fit' => self::choice($s, 'fit', self::FITS, 'pad', 'size.fit')];
        }
        $audio = [];
        /** @var mixed $track */
        foreach (self::list($data, 'audio', 0, self::MAX_TRACKS) as $i => $track) {
            $audio[] = self::track($track, "audio[$i]", $files);
        }
        $texts = [];
        /** @var mixed $text */
        foreach (self::list($data, 'texts', 0, self::MAX_TEXTS) as $i => $text) {
            $texts[] = self::text($text, "texts[$i]");
        }
        $output = ($data['output'] ?? null) === null ? [] : self::object($data['output'], 'output');
        self::only($output, ['crf'], 'output');
        $subtitles = ($data['subtitles'] ?? null) === null ? null : self::subtitles($data['subtitles'], $files);
        if ($subtitles !== null) {
            // a font file is only a font: a clip, a track or the subtitles themselves would be read whole by libass
            $used = [...array_column($clips, 'file'), ...array_column($audio, 'file'), ...($subtitles['file'] === null ? [] : [$subtitles['file']])];
            if (array_intersect($subtitles['fonts'], $used) !== []) {
                throw new RecipeException('subtitles.fonts: a font file is not a clip, a track or the subtitles');
            }
        }
        return new self(
            $clips,
            $transition,
            $size,
            (int) self::number($data, 'fps', 1, 60, 30, 'fps', true),
            ($data['color'] ?? null) === null ? null : self::color($data['color'], 'color'),
            self::number($data, 'clip_volume', 0, 4, 1, 'clip_volume'),
            $audio,
            $texts,
            $subtitles,
            (int) self::number($output, 'crf', 14, 40, 20, 'output.crf', true),
        );
    }

    /** @return Clip */
    private static function clip(mixed $value, string $where, int $files): array {
        $c = self::object($value, $where);
        self::only($c, ['file', 'start', 'end', 'speed', 'mute', 'color'], $where);
        $start = self::number($c, 'start', 0, 86_400, 0, "$where.start");
        $end = ($c['end'] ?? null) === null ? null : self::number($c, 'end', 0, 86_400, 0, "$where.end");
        if ($end !== null && $end <= $start) {
            throw new RecipeException("$where.end must be after start");
        }
        return [
            'file' => self::file($c, $where, $files),
            'start' => $start,
            'end' => $end,
            'speed' => self::number($c, 'speed', 0.25, 4, 1, "$where.speed"),
            'mute' => self::flag($c, 'mute', "$where.mute"),
            'color' => ($c['color'] ?? null) === null ? null : self::color($c['color'], "$where.color"),
        ];
    }

    /** @return Track */
    private static function track(mixed $value, string $where, int $files): array {
        $t = self::object($value, $where);
        self::only($t, ['file', 'volume', 'at', 'start', 'end', 'loop', 'fade_in', 'fade_out'], $where);
        $start = self::number($t, 'start', 0, 86_400, 0, "$where.start");
        $end = ($t['end'] ?? null) === null ? null : self::number($t, 'end', 0, 86_400, 0, "$where.end");
        if ($end !== null && $end <= $start) {
            throw new RecipeException("$where.end must be after start");
        }
        $loop = self::flag($t, 'loop', "$where.loop");
        if ($loop && $end !== null) {
            // a loop repeats the whole file; repeating a piece would keep all of it in memory
            throw new RecipeException("$where: loop repeats the whole file, end goes without loop");
        }
        return [
            'file' => self::file($t, $where, $files),
            'volume' => self::number($t, 'volume', 0, 4, 1, "$where.volume"),
            'at' => self::number($t, 'at', 0, 600, 0, "$where.at"),
            'start' => $start,
            'end' => $end,
            'loop' => $loop,
            'fade_in' => self::number($t, 'fade_in', 0, 10, 0, "$where.fade_in"),
            'fade_out' => self::number($t, 'fade_out', 0, 10, 0, "$where.fade_out"),
        ];
    }

    /** @return Text */
    private static function text(mixed $value, string $where): array {
        $t = self::object($value, $where);
        self::only($t, ['text', 'start', 'end', 'position', 'size', 'color', 'border', 'border_color', 'box'], $where);
        $start = self::number($t, 'start', 0, 600, 0, "$where.start");
        $end = ($t['end'] ?? null) === null ? null : self::number($t, 'end', 0, 600, 0, "$where.end");
        if ($end !== null && $end <= $start) {
            throw new RecipeException("$where.end must be after start");
        }
        return [
            'text' => self::words($t, 'text', "$where.text"),
            'start' => $start,
            'end' => $end,
            'position' => self::choice($t, 'position', self::POSITIONS, 'bottom', "$where.position"),
            'size' => (int) self::number($t, 'size', 8, 300, 64, "$where.size", true),
            'color' => self::colour($t, 'color', 'white', "$where.color"),
            'border' => (int) self::number($t, 'border', 0, 20, 3, "$where.border", true),
            'border_color' => self::colour($t, 'border_color', 'black', "$where.border_color"),
            'box' => self::flag($t, 'box', "$where.box"),
        ];
    }

    /** @return Subtitles */
    private static function subtitles(mixed $value, int $files): array {
        $s = self::object($value, 'subtitles');
        self::only($s, ['file', 'cues', 'size', 'color', 'position', 'font', 'fonts', 'bold', 'border', 'border_color', 'shadow'], 'subtitles');
        $cues = [];
        /** @var mixed $cue */
        foreach (self::list($s, 'cues', 0, self::MAX_CUES) as $i => $cue) {
            $c = self::object($cue, "subtitles.cues[$i]");
            self::only($c, ['start', 'end', 'text'], "subtitles.cues[$i]");
            $start = self::number($c, 'start', 0, 600, 0, "subtitles.cues[$i].start");
            $end = self::number($c, 'end', 0, 600, 0, "subtitles.cues[$i].end");
            if ($end <= $start) {
                throw new RecipeException("subtitles.cues[$i].end must be after start");
            }
            $cues[] = ['start' => $start, 'end' => $end, 'text' => self::words($c, 'text', "subtitles.cues[$i].text")];
        }
        $file = ($s['file'] ?? null) === null ? null : self::file($s, 'subtitles', $files);
        if ($file === null && $cues === []) {
            throw new RecipeException('subtitles: give a file or cues');
        }
        return [
            'file' => $file,
            'cues' => $cues,
            'size' => (int) self::number($s, 'size', 8, 300, 48, 'subtitles.size', true),
            'color' => self::colour($s, 'color', 'white', 'subtitles.color'),
            'position' => self::choice($s, 'position', self::SUBTITLE_POSITIONS, 'bottom', 'subtitles.position'),
            'font' => self::font($s),
            'fonts' => self::fonts($s, $files),
            'bold' => self::flag($s, 'bold', 'subtitles.bold'),
            'border' => (int) self::number($s, 'border', 0, 20, 2, 'subtitles.border', true),
            'border_color' => self::colour($s, 'border_color', 'black', 'subtitles.border_color'),
            'shadow' => (int) self::number($s, 'shadow', 0, 10, 0, 'subtitles.shadow', true),
        ];
    }

    /**
     * The family of the font of subtitles: letters, digits, spaces, '-' and '_' only — it goes inside force_style.
     *
     * @param array<array-key, mixed> $s
     */
    private static function font(array $s): string {
        /** @var mixed $font */
        $font = $s['font'] ?? null;
        if ($font === null) {
            return self::DEFAULT_FONT;
        }
        if (!is_string($font) || preg_match('/^[\p{L}\p{N} _-]{1,64}$/u', $font) !== 1) {
            throw new RecipeException('subtitles.font is the family of a font: letters, digits, spaces, - and _, up to 64');
        }
        return $font;
    }

    /**
     * Files of fonts (TTF, OTF) for libass, by their numbers.
     *
     * @param array<array-key, mixed> $s
     * @return list<int>
     */
    private static function fonts(array $s, int $files): array {
        $fonts = [];
        /** @var mixed $font */
        foreach (self::list($s, 'fonts', 0, self::MAX_FONTS) as $font) {
            if (!is_int($font) || $font < 0 || $font >= min($files, self::MAX_FILES)) {
                throw new RecipeException(sprintf('subtitles.fonts holds numbers of sent files, 0 to %d', max(0, min($files, self::MAX_FILES) - 1)));
            }
            $fonts[] = $font;
        }
        return array_values(array_unique($fonts));
    }

    /** @return Color */
    private static function color(mixed $value, string $where): array {
        $c = self::object($value, $where);
        self::only($c, ['brightness', 'contrast', 'saturation', 'gamma'], $where);
        return [
            'brightness' => self::number($c, 'brightness', -1, 1, 0, "$where.brightness"),
            'contrast' => self::number($c, 'contrast', 0, 3, 1, "$where.contrast"),
            'saturation' => self::number($c, 'saturation', 0, 3, 1, "$where.saturation"),
            'gamma' => self::number($c, 'gamma', 0.1, 10, 1, "$where.gamma"),
        ];
    }

    /** @param array<array-key, mixed> $o */
    private static function file(array $o, string $where, int $files): int {
        /** @var mixed $file */
        $file = $o['file'] ?? null;
        if (!is_int($file) || $file < 0 || $file >= min($files, self::MAX_FILES)) {
            throw new RecipeException(sprintf('%s.file is the number of a sent file, 0 to %d', $where, max(0, min($files, self::MAX_FILES) - 1)));
        }
        return $file;
    }

    /** @param array<array-key, mixed> $o */
    private static function number(array $o, string $key, float $min, float $max, float $default, string $where, bool $whole = false): float {
        /** @var mixed $value */
        $value = $o[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_int($value) && !is_float($value) || ($whole && !is_int($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new RecipeException(sprintf('%s is a %s from %s to %s', $where, $whole ? 'whole number' : 'number', self::n($min), self::n($max)));
        }
        return (float) $value;
    }

    private static function n(float $value): string {
        return rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
    }

    /** @param array<array-key, mixed> $o */
    private static function even(array $o, string $key): int {
        /** @var mixed $value */
        $value = $o[$key] ?? null;
        if (!is_int($value) || $value < 16 || $value > self::MAX_SIDE || $value % 2 !== 0) {
            throw new RecipeException("size.$key is an even whole number from 16 to 3840");
        }
        return $value;
    }

    /** @param array<array-key, mixed> $o */
    private static function flag(array $o, string $key, string $where): bool {
        /** @var mixed $value */
        $value = $o[$key] ?? false;
        if (!is_bool($value)) {
            throw new RecipeException("$where is true or false");
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $o
     * @param list<string> $allowed
     */
    private static function choice(array $o, string $key, array $allowed, string $default, string $where): string {
        /** @var mixed $value */
        $value = $o[$key] ?? $default;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new RecipeException(sprintf('%s is one of: %s', $where, implode(', ', $allowed)));
        }
        return $value;
    }

    /**
     * A colour as #RRGGBB: a name of the list or a hex value.
     *
     * @param array<array-key, mixed> $o
     */
    private static function colour(array $o, string $key, string $default, string $where): string {
        /** @var mixed $value */
        $value = $o[$key] ?? $default;
        if (is_string($value) && isset(self::COLORS[$value])) {
            return self::COLORS[$value];
        }
        if (is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}\z/', $value) === 1) {
            return strtoupper($value);
        }
        throw new RecipeException(sprintf('%s is #RRGGBB or one of: %s', $where, implode(', ', array_keys(self::COLORS))));
    }

    /** @param array<array-key, mixed> $o */
    private static function words(array $o, string $key, string $where): string {
        /** @var mixed $value */
        $value = $o[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > self::MAX_TEXT || !mb_check_encoding($value, 'UTF-8')) {
            throw new RecipeException(sprintf('%s is text of 1 to %d characters', $where, self::MAX_TEXT));
        }
        // control characters other than a line break would only break the picture
        return (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $value);
    }

    /** @return array<array-key, mixed> */
    private static function object(mixed $value, string $where): array {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new RecipeException("$where is an object");
        }
        /** @var array<array-key, mixed> $value */
        return $value;
    }

    /**
     * @param array<array-key, mixed> $o
     * @return list<mixed>
     */
    private static function list(array $o, string $key, int $min, int $max): array {
        /** @var mixed $value */
        $value = $o[$key] ?? [];
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            throw new RecipeException(sprintf('%s is a list of %d to %d', $key, $min, $max));
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $o
     * @param list<string> $known
     */
    private static function only(array $o, array $known, string $where): void {
        foreach (array_keys($o) as $key) {
            if (!in_array($key, $known, true)) {
                throw new RecipeException(sprintf('%s: unknown field %s; known: %s', $where, (string) $key, implode(', ', $known)));
            }
        }
    }
}
