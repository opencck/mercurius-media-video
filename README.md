**English** | [Русский](README.ru.md) | [中文](README.cn.md)

# mercurius-media-video

A small HTTP service around ffmpeg on [AMPHP](https://amphp.org): the frames and the sound of a video, audio
conversion, and editing of several clips into one MP4 by a JSON recipe. It is a service of [Mercurius](https://github.com/opencck/mercurius) and can be used on its own. When the
service runs, the agent turns a video into frames and speech for models that do not watch video. Without it the agent
works too, it just has no video tool.

## API

Every route except `/health` needs `Authorization: Bearer <MEDIA_VIDEO_TOKEN>`. The file goes in the request body.

| Route | Answer |
|---|---|
| `GET /health` | `{"status":"ok","module":"media-video"}` |
| `POST /frames?count=8` | JSON `{"seconds": 12.5, "frames": [base64 JPEG, …], "audio": base64 M4A or null}`. Up to 32 frames spread over the video, 768 px wide; the sound is mono 16 kHz |
| `POST /audio?format=mp3` | the sound as `mp3`, `wav`, `ogg` or `m4a`, mono 16 kHz |
| `POST /probe` | JSON `{"seconds", "width", "height", "fps", "video", "audio", "bytes"}`: length, frame, rate, codecs |
| `POST /edit` | `multipart/form-data`: the field `recipe` (JSON) and the files `file0` … `file15`; the answer is an MP4 (H.264 + AAC), with `x-media-seconds`, `x-media-width`, `x-media-height` |

The recipe of `/edit` describes the result, not ffmpeg filters: clips with cuts (`start`/`end`), speed 0.25–4 (the
pitch of the sound stays), mute and colour (`brightness`, `contrast`, `saturation`, `gamma`); one of 18 transitions or a
plain join; the frame (`size` up to 3840×2160, `fit`: `pad`, `crop`, `stretch`; scaling with lanczos, so 1920×1080 from
a smaller clip works too) and `fps`; the volume of the clips; up to 8 sound tracks with a start, loop and fades; up to 50
texts (DejaVu Sans, Cyrillic included); subtitles from an SRT/ASS file (its own styles kept) or from cues with a font, outline and shadow; fonts can be sent with the request. Every clip is brought to one frame,
rate, pixel format and 48 kHz stereo. A result is at most 600 s. The full description is in [BRIEF.md](BRIEF.md#монтаж).

```sh
curl -H "Authorization: Bearer $TOKEN" -o out.mp4 \
  -F 'recipe={"clips":[{"file":0},{"file":1,"start":2}],"transition":{"type":"fade","seconds":0.5},
              "size":{"width":1080,"height":1920},"audio":[{"file":2,"volume":0.3,"loop":true}],
              "texts":[{"text":"Hello","end":3,"position":"top"}]}' \
  -F file0=@a.mp4 -F file1=@b.mov -F file2=@music.mp3 http://media-video:8091/edit
```

Errors: `401` without the token, `400` for a wrong recipe (the message names the field), `413` for a file over the limit, `422` when ffmpeg cannot read the file (with
`error`), `500` without details.

ffmpeg runs without a shell, with two threads and a time limit; each request gets its own temporary folder, which is
removed afterwards. Files of `/edit` go to disk as they arrive and the result is sent from disk.

## Settings

| Variable | Default | Meaning |
|---|---|---|
| `MEDIA_VIDEO_TOKEN` | — | required, 16+ characters |
| `MEDIA_VIDEO_PORT` | `8091` | port |
| `MEDIA_VIDEO_HOST` | `0.0.0.0` | address |
| `MEDIA_VIDEO_MAX_MB` | `25` | the largest file (1–2000); for `/edit`, all files together |
| `MEDIA_VIDEO_TIMEOUT` | `120` | seconds for one ffmpeg run (10–1800) |

Temporary files live in `/tmp`; for editing give it room for the inputs and the result (in Mercurius: tmpfs of
`MEDIA_VIDEO_TMP_MB`).

## Run

```sh
docker build -t mercurius-media-video .
docker run --rm -e MEDIA_VIDEO_TOKEN=$(openssl rand -hex 32) -p 8091:8091 mercurius-media-video
```

In Mercurius the service is in the compose profile `media-video`: add it to `COMPOSE_PROFILES` and set
`MEDIA_VIDEO_TOKEN` in `.env`.

## Development

```sh
composer install
composer check   # PHPUnit, PHPStan, Psalm
```

The ffmpeg tests run where ffmpeg is installed (for example in the image) and are skipped elsewhere.

## License

MIT
