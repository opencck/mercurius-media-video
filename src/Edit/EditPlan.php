<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Edit;

/** What ffmpeg runs for an edit: its arguments (without the program), the files to write first, what comes out. */
final class EditPlan {
    /**
     * @param list<string> $args
     * @param array<string, string> $files path => content, written before the run (texts, subtitles)
     */
    public function __construct(
        public readonly array $args,
        public readonly array $files,
        public readonly float $seconds,
        public readonly int $width,
        public readonly int $height,
    ) {}
}
