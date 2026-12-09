[English](README.md) | **Русский** | [中文](README.cn.md)

# mercurius-media-video

Небольшой HTTP-сервис вокруг ffmpeg на [AMPHP](https://amphp.org): кадры и звук видео, конвертация аудио, монтаж
нескольких роликов в один MP4 по описанию в JSON. Сервис
[Меркуриуса (Меркурия)](https://github.com/opencck/mercurius), работает и сам по себе. Когда сервис запущен, агент превращает видео в
кадры и речь для моделей, которые не смотрят видео. Без сервиса агент тоже работает — просто без инструмента для видео.

## API

Все пути, кроме `/health`, требуют `Authorization: Bearer <MEDIA_VIDEO_TOKEN>`. Файл — в теле запроса.

| Путь | Ответ |
|---|---|
| `GET /health` | `{"status":"ok","module":"media-video"}` |
| `POST /frames?count=8` | JSON `{"seconds": 12.5, "frames": [JPEG в base64, …], "audio": M4A в base64 или null}`. До 32 кадров по всему видео, ширина 768 px; звук — моно 16 кГц |
| `POST /audio?format=mp3` | звук в `mp3`, `wav`, `ogg` или `m4a`, моно 16 кГц |
| `POST /probe` | JSON `{"seconds", "width", "height", "fps", "video", "audio", "bytes"}`: длительность, кадр, частота, кодеки |
| `POST /edit` | `multipart/form-data`: поле `recipe` (JSON) и файлы `file0` … `file15`; ответ — MP4 (H.264 + AAC), в заголовках `x-media-seconds`, `x-media-width`, `x-media-height` |

Описание `/edit` говорит, каким должен быть итог, а не какие фильтры звать: ролики с нарезкой (`start`/`end`), скорость
0,25–4 (высота звука сохраняется), без звука и с цветокоррекцией (`brightness`, `contrast`, `saturation`, `gamma`);
один из 18 переходов или склейка встык; кадр (`size` до 3840×2160, `fit`: `pad`, `crop`, `stretch`; масштаб — lanczos,
так что 1920×1080 из ролика поменьше тоже делается) и `fps`; громкость роликов; до 8 звуковых дорожек со сдвигом,
повтором и затуханием; до 50 надписей (DejaVu Sans, кириллица есть); субтитры из файла SRT/ASS (со своими стилями) или из реплик со шрифтом, обводкой и тенью; шрифты можно прислать с запросом. Все ролики
приводятся к одному кадру, частоте, формату пикселей и 48 кГц стерео. Итог — до 600 с. Полное описание — в
[BRIEF.md](BRIEF.md#монтаж).

```sh
curl -H "Authorization: Bearer $TOKEN" -o out.mp4 \
  -F 'recipe={"clips":[{"file":0},{"file":1,"start":2}],"transition":{"type":"fade","seconds":0.5},
              "size":{"width":1080,"height":1920},"audio":[{"file":2,"volume":0.3,"loop":true}],
              "texts":[{"text":"Hello","end":3,"position":"top"}]}' \
  -F file0=@a.mp4 -F file1=@b.mov -F file2=@music.mp3 http://media-video:8091/edit
```

Ошибки: `401` без токена, `400` — неверное описание монтажа (в ответе — какое поле), `413` — файл больше предела, `422` — ffmpeg не прочитал файл (с `error`), `500` — без
подробностей.

ffmpeg запускается без оболочки, в два потока и с пределом времени; у каждого запроса своя временная папка, она
удаляется после ответа. Файлы `/edit` пишутся на диск по мере получения, итог отдаётся с диска.

## Настройки

| Переменная | По умолчанию | Смысл |
|---|---|---|
| `MEDIA_VIDEO_TOKEN` | — | обязательна, от 16 символов |
| `MEDIA_VIDEO_PORT` | `8091` | порт |
| `MEDIA_VIDEO_HOST` | `0.0.0.0` | адрес |
| `MEDIA_VIDEO_MAX_MB` | `25` | наибольший файл (1–2000); у `/edit` — все файлы вместе |
| `MEDIA_VIDEO_TIMEOUT` | `120` | секунд на один запуск ffmpeg (10–1800) |

Временные файлы — в `/tmp`; для монтажа там нужно место под входы и итог (в Меркуриусе — tmpfs размером
`MEDIA_VIDEO_TMP_MB`).

## Запуск

```sh
docker build -t mercurius-media-video .
docker run --rm -e MEDIA_VIDEO_TOKEN=$(openssl rand -hex 32) -p 8091:8091 mercurius-media-video
```

В Меркуриусе сервис — в профиле compose `media-video`: добавьте его в `COMPOSE_PROFILES` и задайте `MEDIA_VIDEO_TOKEN` в
`.env`.

## Разработка

```sh
composer install
composer check   # PHPUnit, PHPStan, Psalm
```

Тесты ffmpeg идут там, где он установлен (например, в образе), и пропускаются в остальных местах.

## Лицензия

MIT
