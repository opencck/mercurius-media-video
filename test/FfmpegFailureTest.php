<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Test;

use Mercurius\MediaVideo\Ffmpeg;
use PHPUnit\Framework\TestCase;

/** spec: services/media-video/BRIEF.md#безопасность-и-пределы — why ffmpeg failed, in words a caller can act on */
final class FfmpegFailureTest extends TestCase {
    public function testAKillByTheMemoryLimitIsNamed(): void {
        self::assertStringContainsString('ran out of memory', Ffmpeg::failure(137, ''));
        self::assertStringContainsString('MEDIA_VIDEO_MEMORY', Ffmpeg::failure(137, "  \n"));
        self::assertSame('Invalid data found', Ffmpeg::failure(1, "Invalid data found\n"));
        self::assertSame('ffmpeg failed with exit code 1', Ffmpeg::failure(1, ''));
    }
}
