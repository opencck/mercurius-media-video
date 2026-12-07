<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Amp\Http\HttpStatus;
use Amp\Http\Server\FormParser\StreamingFormParser;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Mercurius\MediaVideo\Edit\Recipe;
use Mercurius\MediaVideo\Edit\RecipeException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * The HTTP side, behind a bearer token: POST /frames?count=N — the video in the body, JSON with the frames (base64
 * JPEG), the sound (base64 M4A or null) and the length; POST /audio?format=mp3|wav|ogg|m4a — the sound converted;
 * POST /probe — what a file is; POST /edit — a multipart form of a recipe and files, the MP4 back.
 * GET /health is open. A body larger than the limit is refused before it is read whole; files of /edit and /probe go
 * to disk as they come and the answer of /edit is sent from disk, so a long video never sits in memory.
 *
 * spec: services/media-video/BRIEF.md#монтаж
 */
final class Server {
    public function __construct(
        private readonly Transcoder $transcoder,
        #[SensitiveParameter] private readonly string $token,
        private readonly LoggerInterface $logger,
        private readonly int $maxBytes = 25_000_000,
        private readonly ?string $tmp = null,
    ) {}

    /** the JSON of a recipe: more is not a recipe */
    private const MAX_RECIPE = 1_000_000;

    public function respond(Request $request): Response {
        $path = $request->getUri()->getPath();
        if ($path === '/health') {
            return self::json(HttpStatus::OK, ['status' => 'ok', 'module' => 'media-video']);
        }
        if ($request->getMethod() !== 'POST' || !in_array($path, ['/frames', '/audio', '/edit', '/probe'], true)) {
            return new Response(HttpStatus::NOT_FOUND, [], '');
        }
        if (!hash_equals('Bearer ' . $this->token, trim($request->getHeader('authorization') ?? ''))) {
            return new Response(HttpStatus::UNAUTHORIZED, [], '');
        }
        if ($path === '/edit' || $path === '/probe') {
            return $this->onDisk($request, $path);
        }
        try {
            $request->getBody()->increaseSizeLimit($this->maxBytes);
            $body = $request->getBody()->buffer(limit: $this->maxBytes);
            if (strlen($body) > $this->maxBytes) {
                throw new MediaException('too large');
            }
        } catch (Throwable) {
            return self::json(HttpStatus::PAYLOAD_TOO_LARGE, ['error' => sprintf('the file is larger than %d MB', intdiv($this->maxBytes, 1_000_000))]);
        }
        if ($body === '') {
            return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the file goes in the body']);
        }
        parse_str($request->getUri()->getQuery(), $query);
        /** @var mixed $count */
        $count = $query['count'] ?? null;
        /** @var mixed $format */
        $format = $query['format'] ?? null;
        try {
            if ($path === '/frames') {
                $parts = $this->transcoder->frames($body, is_numeric($count) ? (int) $count : 8);
                return self::json(HttpStatus::OK, [
                    'seconds' => $parts->seconds,
                    'frames' => array_map('base64_encode', $parts->frames),
                    'audio' => $parts->audio === null ? null : base64_encode($parts->audio),
                ]);
            }
            return new Response(HttpStatus::OK, ['content-type' => 'application/octet-stream'], $this->transcoder->audio($body, is_string($format) ? $format : 'mp3'));
        } catch (MediaException $e) {
            return self::json(HttpStatus::UNPROCESSABLE_ENTITY, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->logger->error('media-video failed', ['error' => $e::class]);
            return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['error' => 'internal error']);
        }
    }

    /**
     * /edit and /probe: the request gets a folder of its own, removed when the answer is gone (or at once on an error).
     */
    private function onDisk(Request $request, string $path): Response {
        $dir = rtrim($this->tmp ?? sys_get_temp_dir(), '/\\') . '/media-video-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700, true)) {
            $this->logger->error('media-video failed', ['error' => 'temporary folder']);
            return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['error' => 'internal error']);
        }
        $keep = false;
        try {
            $response = $path === '/edit' ? $this->edit($request, $dir) : $this->probe($request, $dir);
            if ($response->getStatus() === HttpStatus::OK && $path === '/edit') {
                $keep = true;
                $out = fopen("$dir/out.mp4", 'rb') ?: throw new MediaException('ffmpeg made no file');
                $response->setBody(new ReadableIterableStream(self::chunks($out)));
                $response->onDispose(static function () use ($out, $dir): void {
                    if (get_resource_type($out) === 'stream') {
                        fclose($out);
                    }
                    self::remove($dir);
                });
            }
            return $response;
        } catch (TooLarge) {
            return self::json(HttpStatus::PAYLOAD_TOO_LARGE, ['error' => sprintf('the files are larger than %d MB', intdiv($this->maxBytes, 1_000_000))]);
        } catch (RecipeException $e) {
            return self::json(HttpStatus::BAD_REQUEST, ['error' => $e->getMessage()]);
        } catch (MediaException $e) {
            return self::json(HttpStatus::UNPROCESSABLE_ENTITY, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->logger->error('media-video failed', ['error' => $e::class]);
            return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['error' => 'internal error']);
        } finally {
            if (!$keep) {
                self::remove($dir);
            }
        }
    }

    private function edit(Request $request, string $dir): Response {
        $recipe = null;
        $files = 0;
        $total = 0;
        try {
            foreach ((new StreamingFormParser(Recipe::MAX_FILES + 1))->parseForm($request, $this->maxBytes + self::MAX_RECIPE + 100_000) as $field) {
                $name = $field->getName();
                if ($name === 'recipe' && $recipe === null) {
                    $recipe = $field->buffer(limit: self::MAX_RECIPE);
                } elseif ($name === 'file' . $files && $files < Recipe::MAX_FILES) {
                    $this->save($field, "$dir/in$files", $total);
                    $files++;
                } else {
                    throw new RecipeException(sprintf('unexpected form field %s: send recipe and file0, file1, … in order (up to %d)', mb_substr($name, 0, 40), Recipe::MAX_FILES));
                }
            }
        } catch (HttpErrorException $e) {
            throw $e->getStatus() === HttpStatus::PAYLOAD_TOO_LARGE ? new TooLarge() : new RecipeException('the form is broken: ' . $e->getMessage());
        }
        if ($recipe === null || $files === 0) {
            throw new RecipeException('send the field recipe and the files file0, file1, …');
        }
        try {
            /** @var mixed $data */
            $data = json_decode($recipe, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RecipeException('recipe is not JSON');
        }
        if (!is_array($data)) {
            throw new RecipeException('recipe is a JSON object');
        }
        $plan = $this->transcoder->edit(Recipe::parse($data, $files), $dir, $files);
        return new Response(HttpStatus::OK, [
            'content-type' => 'video/mp4',
            'x-media-seconds' => (string) $plan->seconds,
            'x-media-width' => (string) $plan->width,
            'x-media-height' => (string) $plan->height,
        ]);
    }

    private function probe(Request $request, string $dir): Response {
        $total = 0;
        $request->getBody()->increaseSizeLimit($this->maxBytes);
        try {
            $this->save($request->getBody(), "$dir/in0", $total);
        } catch (HttpErrorException) {
            throw new TooLarge();
        }
        if ($total === 0) {
            return self::json(HttpStatus::BAD_REQUEST, ['error' => 'the file goes in the body']);
        }
        return self::json(HttpStatus::OK, $this->transcoder->probe("$dir/in0"));
    }

    /**
     * Writes a stream to a file as it comes, counting the bytes of the whole request against the limit. Plain writes
     * to the local tmpfs: quick, and the file is closed at once (no worker process holds it).
     */
    private function save(ReadableStream $from, string $path, int &$total): void {
        $file = fopen($path, 'xb') ?: throw new \RuntimeException('cannot create a temporary file');
        try {
            while (($chunk = $from->read()) !== null) {
                $total += strlen($chunk);
                if ($total > $this->maxBytes) {
                    throw new TooLarge();
                }
                if (fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('the temporary disk is full');
                }
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * The result in pieces of 64 KiB, read as the client takes them.
     *
     * @param resource $file
     * @return \Generator<int, string>
     */
    private static function chunks($file): \Generator {
        while (get_resource_type($file) === 'stream' && !feof($file)) {
            $chunk = fread($file, 65_536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            yield $chunk;
        }
    }

    /** The folder of a request with what is in it, the folder of fonts too: a tmpfs keeps whatever is left. */
    private static function remove(string $dir): void {
        $files = glob("$dir/*");
        foreach ($files === false ? [] : $files as $file) {
            is_dir($file) && !is_link($file) ? self::remove($file) : @unlink($file);
        }
        @rmdir($dir);
    }

    /** @param int<1, 65535> $port */
    public function start(string $host, int $port): SocketHttpServer {
        $server = SocketHttpServer::createForDirectAccess($this->logger, connectionLimit: 64, connectionLimitPerIp: 64);
        $server->expose(new InternetAddress($host, $port));
        $server->start(new ClosureRequestHandler($this->respond(...)), new DefaultErrorHandler());
        return $server;
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): Response {
        return new Response($status, ['content-type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
