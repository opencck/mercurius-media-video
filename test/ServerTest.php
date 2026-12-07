<?php

declare(strict_types=1);

namespace Mercurius\MediaVideo\Test;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use Mercurius\MediaVideo\Edit\EditPlan;
use Mercurius\MediaVideo\Edit\Recipe;
use Mercurius\MediaVideo\MediaException;
use Mercurius\MediaVideo\Server;
use Mercurius\MediaVideo\Transcoder;
use Mercurius\MediaVideo\VideoParts;
use Psr\Log\NullLogger;

use function Amp\ByteStream\buffer;

final class ServerTest extends AsyncTestCase {
    private const TOKEN = 'token-0123456789abcdef';

    public function testHealthIsOpen(): void {
        $response = $this->server()->respond($this->request('/health', '', null, 'GET'));
        self::assertSame(200, $response->getStatus());
        self::assertSame('ok', self::json($response)['status']);
    }

    public function testWithoutTokenIsRefused(): void {
        self::assertSame(401, $this->server()->respond($this->request('/frames', 'video', null))->getStatus());
        self::assertSame(401, $this->server()->respond($this->request('/frames', 'video', 'wrong-token-0123456789'))->getStatus());
    }

    public function testUnknownPathIsNotFound(): void {
        self::assertSame(404, $this->server()->respond($this->request('/shell', 'x'))->getStatus());
        self::assertSame(404, $this->server()->respond($this->request('/frames', '', self::TOKEN, 'GET'))->getStatus());
    }

    public function testEmptyBodyIsRefused(): void {
        self::assertSame(400, $this->server()->respond($this->request('/frames', ''))->getStatus());
    }

    public function testTooLargeBodyIsRefused(): void {
        $response = (new Server(new FakeTranscoder(), self::TOKEN, new NullLogger(), 10))->respond($this->request('/frames', str_repeat('v', 11)));
        self::assertSame(413, $response->getStatus());
    }

    public function testFramesComeAsBase64(): void {
        $fake = new FakeTranscoder();
        $response = $this->server($fake)->respond($this->request('/frames?count=3', 'video-bytes'));
        self::assertSame(200, $response->getStatus());
        $json = self::json($response);
        self::assertSame(12.5, $json['seconds']);
        self::assertSame([base64_encode('f1'), base64_encode('f2')], $json['frames']);
        self::assertSame(base64_encode('sound'), $json['audio']);
        self::assertSame(['video-bytes', 3], $fake->framesCall);
    }

    public function testFramesCountDefaultsToEight(): void {
        $fake = new FakeTranscoder();
        $this->server($fake)->respond($this->request('/frames?count=x', 'v'));
        self::assertSame(['v', 8], $fake->framesCall);
    }

    public function testAudioReturnsBytes(): void {
        $fake = new FakeTranscoder();
        $response = $this->server($fake)->respond($this->request('/audio?format=wav', 'in'));
        self::assertSame(200, $response->getStatus());
        self::assertSame('wav:in', buffer($response->getBody()));
    }

    public function testMediaErrorIsUnprocessable(): void {
        $fake = new FakeTranscoder();
        $fake->fail = new MediaException('not a video');
        $response = $this->server($fake)->respond($this->request('/frames', 'x'));
        self::assertSame(422, $response->getStatus());
        self::assertSame('not a video', self::json($response)['error']);
    }

    public function testOtherErrorHidesDetails(): void {
        $fake = new FakeTranscoder();
        $fake->fail = new \RuntimeException('/tmp/secret path');
        $response = $this->server($fake)->respond($this->request('/frames', 'x'));
        self::assertSame(500, $response->getStatus());
        self::assertSame('internal error', self::json($response)['error']);
    }

    public function testEditStreamsTheFilesAndSendsTheResult(): void {
        $fake = new FakeTranscoder();
        $tmp = self::tmp();
        $server = new Server($fake, self::TOKEN, new NullLogger(), 1000, $tmp);
        $response = $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0},{"file":1}]}', 'file0' => 'first', 'file1' => 'second']));

        self::assertSame(200, $response->getStatus());
        self::assertSame('video/mp4', $response->getHeader('content-type'));
        self::assertSame('3.5', $response->getHeader('x-media-seconds'));
        self::assertSame('1080', $response->getHeader('x-media-width'));
        self::assertSame('1920', $response->getHeader('x-media-height'));
        self::assertSame('mp4:first+second', buffer($response->getBody()));
        self::assertSame(2, $fake->editFiles);
        unset($response);
        \Amp\delay(0.05);
        $left = [];
        foreach (\Amp\File\listFiles($tmp) as $d) {
            $left[] = $d . ':' . implode('/', \Amp\File\listFiles("$tmp/$d"));
        }
        self::assertSame([], $left, 'the folder of the request is removed after the answer');
    }

    /**
     * spec: services/media-video/BRIEF.md#монтаж — the folder of a request goes with its fonts: the fonts of libass lie
     * in a folder inside it, and a tmpfs kept every such folder
     */
    public function testTheFolderOfAnEditGoesWithItsFonts(): void {
        $tmp = self::tmp();
        $fake = new FakeTranscoder();
        $fake->fonts = true;
        $server = new Server($fake, self::TOKEN, new NullLogger(), 1000, $tmp);
        $response = $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0}]}', 'file0' => 'a']));
        self::assertSame(200, $response->getStatus());
        buffer($response->getBody());
        unset($response);
        \Amp\delay(0.05);

        self::assertSame([], \Amp\File\listFiles($tmp));

        $fake->fail = new MediaException('Invalid data found');
        $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0}]}', 'file0' => 'a']));
        self::assertSame([], \Amp\File\listFiles($tmp), 'and after an error too');
    }

    public function testEditWithAWrongRecipeNamesTheField(): void {
        $tmp = self::tmp();
        $server = new Server(new FakeTranscoder(), self::TOKEN, new NullLogger(), 1000, $tmp);
        $response = $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0,"speed":9}]}', 'file0' => 'a']));

        self::assertSame(400, $response->getStatus());
        $error = self::json($response)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('clips[0].speed', $error);
        self::assertSame([], \Amp\File\listFiles($tmp));
    }

    public function testEditRefusesWhatItDoesNotExpect(): void {
        $server = new Server(new FakeTranscoder(), self::TOKEN, new NullLogger(), 1000, self::tmp());
        $cases = [
            'no recipe' => ['file0' => 'a'],
            'not JSON' => ['recipe' => '{', 'file0' => 'a'],
            'unknown field' => ['recipe' => '{"clips":[{"file":0}]}', 'file0' => 'a', 'script' => 'x'],
            'a gap in files' => ['recipe' => '{"clips":[{"file":0}]}', 'file0' => 'a', 'file2' => 'b'],
            'no files' => ['recipe' => '{"clips":[{"file":0}]}'],
        ];
        foreach ($cases as $case => $fields) {
            self::assertSame(400, $server->respond($this->multipart('/edit', $fields))->getStatus(), $case);
        }
    }

    public function testEditFilesOverTheLimitAreRefused(): void {
        $tmp = self::tmp();
        $server = new Server(new FakeTranscoder(), self::TOKEN, new NullLogger(), 10, $tmp);
        $response = $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0},{"file":1}]}', 'file0' => '123456', 'file1' => '123456']));

        self::assertSame(413, $response->getStatus());
        self::assertSame([], \Amp\File\listFiles($tmp));
    }

    public function testEditErrorOfFfmpegIsUnprocessable(): void {
        $fake = new FakeTranscoder();
        $fake->fail = new MediaException('Invalid data found');
        $server = new Server($fake, self::TOKEN, new NullLogger(), 1000, self::tmp());
        $response = $server->respond($this->multipart('/edit', ['recipe' => '{"clips":[{"file":0}]}', 'file0' => 'a']));
        self::assertSame(422, $response->getStatus());
    }

    public function testProbeDescribesTheFile(): void {
        $tmp = self::tmp();
        $server = new Server(new FakeTranscoder(), self::TOKEN, new NullLogger(), 1000, $tmp);
        $response = $server->respond($this->request('/probe', 'clip-bytes'));

        self::assertSame(200, $response->getStatus());
        $json = self::json($response);
        self::assertSame(10, $json['bytes']);
        self::assertSame('h264', $json['video']);
        self::assertSame([], \Amp\File\listFiles($tmp));
    }

    private function server(?Transcoder $transcoder = null): Server {
        return new Server($transcoder ?? new FakeTranscoder(), self::TOKEN, new NullLogger());
    }

    private static function tmp(): string {
        $dir = sys_get_temp_dir() . '/media-video-test-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        return $dir;
    }

    /** @param array<string, string> $fields */
    private function multipart(string $path, array $fields): Request {
        $boundary = 'b0undary' . bin2hex(random_bytes(4));
        $body = '';
        foreach ($fields as $name => $value) {
            $file = str_starts_with($name, 'file') ? "; filename=\"$name.bin\"\r\nContent-Type: application/octet-stream" : '';
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"$file\r\n\r\n$value\r\n";
        }
        $body .= "--$boundary--\r\n";
        return new Request(
            $this->createMock(Client::class),
            'POST',
            Http::new('http://media-video:8091' . $path),
            ['authorization' => 'Bearer ' . self::TOKEN, 'content-type' => "multipart/form-data; boundary=$boundary"],
            $body,
        );
    }

    /** @param non-empty-string $method */
    private function request(string $path, string $body, ?string $token = self::TOKEN, string $method = 'POST'): Request {
        return new Request(
            $this->createMock(Client::class),
            $method,
            Http::new('http://media-video:8091' . $path),
            $token === null ? [] : ['authorization' => 'Bearer ' . $token],
            $body,
        );
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array {
        $decoded = json_decode(buffer($response->getBody()), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
    }
}

final class FakeTranscoder implements Transcoder {
    /** @var array{string, int}|null */
    public ?array $framesCall = null;
    public ?\Throwable $fail = null;
    public bool $fonts = false;

    public function frames(string $video, int $count): VideoParts {
        if ($this->fail !== null) {
            throw $this->fail;
        }
        $this->framesCall = [$video, $count];
        return new VideoParts(12.5, ['f1', 'f2'], 'sound');
    }

    public function audio(string $input, string $format): string {
        if ($this->fail !== null) {
            throw $this->fail;
        }
        return $format . ':' . $input;
    }

    public ?int $editFiles = null;

    public function probe(string $file): array {
        return ['seconds' => 2.0, 'width' => 720, 'height' => 1280, 'fps' => 30.0, 'video' => 'h264', 'audio' => 'aac', 'bytes' => (int) filesize($file)];
    }

    public function edit(Recipe $recipe, string $dir, int $files): EditPlan {
        if ($this->fonts) {
            mkdir("$dir/fonts");
            file_put_contents("$dir/fonts/in9", 'font');
        }
        if ($this->fail !== null) {
            throw $this->fail;
        }
        $this->editFiles = $files;
        $parts = [];
        for ($k = 0; $k < $files; $k++) {
            $parts[] = (string) file_get_contents("$dir/in$k");
        }
        file_put_contents("$dir/out.mp4", 'mp4:' . implode('+', $parts));
        return new EditPlan(["$dir/out.mp4"], [], 3.5, 1080, 1920);
    }
}
