[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

# mercurius-media-video

一个基于 [AMPHP](https://amphp.org) 围绕 ffmpeg 构建的小型 HTTP 服务：提取视频的画面帧和声音，进行音频转换，并按 JSON 描述把多个片段剪辑成一个 MP4。它是 [Mercurius](https://github.com/opencck/mercurius) 的一个模块，也可以单独使用。模块运行时，智能体会把视频转成画面帧和语音，供不能观看视频的模型使用。没有它智能体照样能工作，
只是没有视频工具。

## API

除 `/health` 外，每个路由都需要 `Authorization: Bearer <MEDIA_VIDEO_TOKEN>`。文件放在请求体中。

| 路由 | 响应 |
|---|---|
| `GET /health` | `{"status":"ok","module":"media-video"}` |
| `POST /frames?count=8` | JSON `{"seconds": 12.5, "frames": [base64 JPEG, …], "audio": base64 M4A or null}`。在视频中均匀取至多 32 帧，宽 768 px；声音为单声道 16 kHz |
| `POST /audio?format=mp3` | 声音，格式为 `mp3`、`wav`、`ogg` 或 `m4a`，单声道 16 kHz |
| `POST /probe` | JSON `{"seconds", "width", "height", "fps", "video", "audio", "bytes"}`：时长、画面尺寸、帧率、编解码器 |
| `POST /edit` | `multipart/form-data`：字段 `recipe`（JSON）和文件 `file0` … `file15`；响应为 MP4（H.264 + AAC），头部带 `x-media-seconds`、`x-media-width`、`x-media-height` |

`/edit` 的描述说明结果应是什么样，而不是调用哪些 ffmpeg 滤镜：片段可裁剪（`start`/`end`）、变速 0.25–4（音高不变）、
静音和调色（`brightness`、`contrast`、`saturation`、`gamma`）；18 种转场之一或直接拼接；画面（`size` 最大 3840×2160，
`fit`：`pad`、`crop`、`stretch`；用 lanczos 缩放，因此也能把较小的片段放大到 1920×1080）和 `fps`；片段音量；最多 8 条
音轨，可设起点、循环和淡入淡出；最多 50 条文字（DejaVu Sans，含西里尔字母）；来自 SRT/ASS 文件（保留其自身样式）或台词列表的字幕，台词可设字体、描边和阴影；字体文件可随请求发送。所有片段
都统一为相同的画面、帧率、像素格式和 48 kHz 立体声。结果最长 600 秒。完整说明见 [BRIEF.md](BRIEF.md#монтаж)。

```sh
curl -H "Authorization: Bearer $TOKEN" -o out.mp4 \
  -F 'recipe={"clips":[{"file":0},{"file":1,"start":2}],"transition":{"type":"fade","seconds":0.5},
              "size":{"width":1080,"height":1920},"audio":[{"file":2,"volume":0.3,"loop":true}],
              "texts":[{"text":"Hello","end":3,"position":"top"}]}' \
  -F file0=@a.mp4 -F file1=@b.mov -F file2=@music.mp3 http://media-video:8091/edit
```

错误：没有令牌返回 `401`，剪辑描述有误返回 `400`（消息中指明字段），文件超过限制返回 `413`，ffmpeg 无法读取文件时返回 `422`（附带
`error`），`500` 不附带细节。

ffmpeg 不经过 shell 运行，使用两个线程并有时间限制；每个请求都有自己的临时文件夹，处理完后会被删除。`/edit` 的文件边接收边写入磁盘，结果也从磁盘发送。

## 设置

| 变量 | 默认值 | 含义 |
|---|---|---|
| `MEDIA_VIDEO_TOKEN` | — | 必填，至少 16 个字符 |
| `MEDIA_VIDEO_PORT` | `8091` | 端口 |
| `MEDIA_VIDEO_HOST` | `0.0.0.0` | 地址 |
| `MEDIA_VIDEO_MAX_MB` | `25` | 文件的最大大小（1–2000）；对 `/edit` 是所有文件之和 |
| `MEDIA_VIDEO_TIMEOUT` | `120` | 单次 ffmpeg 运行的秒数（10–1800） |

临时文件位于 `/tmp`；剪辑时需要为输入和结果留出空间（在 Mercurius 中为大小 `MEDIA_VIDEO_TMP_MB` 的 tmpfs）。

## 运行

```sh
docker build -t mercurius-media-video .
docker run --rm -e MEDIA_VIDEO_TOKEN=$(openssl rand -hex 32) -p 8091:8091 mercurius-media-video
```

在 Mercurius 中，该服务位于 compose 配置 `media-video` 下：把它加入 `COMPOSE_PROFILES`，并在 `.env` 中设置
`MEDIA_VIDEO_TOKEN`。

## 开发

```sh
composer install
composer check   # PHPUnit, PHPStan, Psalm
```

ffmpeg 测试在已安装 ffmpeg 的环境（例如镜像中）运行，其他环境会跳过。

## 许可证

MIT
