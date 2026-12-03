<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo;

/**
 * What the service does with a media file: frames and sound of a video, audio in another format.
 */
interface Transcoder {
    /**
     * Up to $count frames evenly over the video (JPEG, 768 px wide) and its sound (M4A, mono 16 kHz; null — none).
     *
     * @throws MediaException the file is not a video ffmpeg reads, or it took too long
     */
    public function frames(string $video, int $count): VideoParts;

    /**
     * The sound of an audio or video file in $format (mp3, wav, ogg, m4a), mono 16 kHz — what speech models take.
     *
     * @throws MediaException
     */
    public function audio(string $input, string $format): string;

    /**
     * What a file is: length, frame, frame rate, codecs (null — no such stream), size in bytes.
     *
     * @return array{seconds: float, width: int, height: int, fps: float, video: ?string, audio: ?string, bytes: int}
     * @throws MediaException not a file ffprobe reads
     */
    public function probe(string $file): array;

    /**
     * Edits the files $dir/in0 … in{$files-1} by the recipe into $dir/out.mp4.
     *
     * @throws Edit\RecipeException the recipe does not fit the files (a clip past the end, a file without video)
     * @throws MediaException ffmpeg failed or took too long
     */
    public function edit(Edit\Recipe $recipe, string $dir, int $files): Edit\EditPlan;
}
