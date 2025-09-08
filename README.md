## VOD App (Laravel) — Upload, Transcode to HLS, and Stream

A production-ready Laravel service to upload MP4 videos, transcode them to HLS using FFmpeg via a queue worker, and stream playlists/segments through Nginx.

### Architecture

- **app (PHP-FPM)**: Laravel API serving uploads and metadata
- **worker**: Laravel queue worker performing FFmpeg transcoding
- **db**: MySQL 8 with persistent volume
- **redis**: Redis 7 for queues/cache/sessions
- **host Nginx**: Reverse proxy and static serving for `/storage/videos/**` HLS outputs

HLS output is written into a host bind mount at `/srv/vod/storage/videos`, which Nginx serves directly.

## Requirements

- Docker and Docker Compose v2
- Ubuntu host with Nginx (or use the included container Nginx config as an alternative)
- Optional: `ffprobe`/`ffplay`/VLC for validating streams

## Quick Start (Local or Single Server)

1) Prepare host storage (HLS outputs)

```bash
sudo mkdir -p /srv/vod/storage/videos
sudo chown -R 33:33 /srv/vod/storage/videos   # www-data uid in php:fpm
sudo chmod -R ug+rwX /srv/vod/storage/videos
```

2) Environment

- Either create a `.env` next to `docker-compose.yml` or export env vars before running Compose. Minimal set:

```bash
cat > .env <<'EOF'
APP_URL=http://your-host-or-domain
APP_KEY=base64:CHANGE_ME_LATER
DB_DATABASE=vod
DB_USERNAME=vod
DB_PASSWORD=vod_pass
MYSQL_ROOT_PASSWORD=root_pass
EOF
```

3) Build and start

```bash
docker compose build --no-cache app worker
docker compose up -d db redis
docker compose up -d app worker
```

4) Initialize Laravel

```bash
docker compose exec app php artisan key:generate --force
docker compose exec app php artisan migrate --force
docker compose exec app php artisan storage:link
```

5) Verify health

- App PHP-FPM listens on `127.0.0.1:9000` for host Nginx.
- Redis and MySQL will show as healthy in `docker ps` after startup.

## Host Nginx Configuration

Use `docker/nginx/host-nginx.conf` on the Ubuntu host. Update `server_name` and place it in `/etc/nginx/sites-available/vod-app`, then enable:

```bash
sudo cp docker/nginx/host-nginx.conf /etc/nginx/sites-available/vod-app
sudo sed -i 's/YOUR_DOMAIN_OR_IP/your-host-or-domain/g' /etc/nginx/sites-available/vod-app
sudo ln -sf /etc/nginx/sites-available/vod-app /etc/nginx/sites-enabled/vod-app
sudo nginx -t && sudo systemctl reload nginx
```

This config:
- Serves `/storage/videos/**` from the host path `/srv/vod/storage/videos/` (HLS outputs)
- Forwards application requests to PHP-FPM at `127.0.0.1:9000`

Alternative: Run Nginx inside Docker using `docker/nginx/app.conf` and add a `web` service that proxies to `app:9000`.

## API

- **POST** `/api/videos` — Upload an MP4 (up to ~2GB)
  - Body: `multipart/form-data`
    - `file`: the `.mp4` file
  - Response (202 Accepted):
    ```json
    { "id": 3, "status": "processing", "source": "http://.../storage/videos/3/source.mp4", "playback": null }
    ```

- **GET** `/api/videos/{id}` — Retrieve status and playback URLs
  - Response (200 OK when ready):
    ```json
    {
      "id": 3,
      "status": "ready",
      "meta": { "variants": ["1080p","720p","480p","360p"], "segment_duration": 4, "packager": "ffmpeg hls" },
      "playback": {
        "master_m3u8": "http://.../storage/videos/3/hls/master.m3u8",
        "variants": {
          "1080p": "http://.../storage/videos/3/hls/1080p/stream.m3u8",
          "720p":  "http://.../storage/videos/3/hls/720p/stream.m3u8",
          "480p":  "http://.../storage/videos/3/hls/480p/stream.m3u8",
          "360p":  "http://.../storage/videos/3/hls/360p/stream.m3u8"
        }
      }
    }
    ```

### cURL examples

```bash
# Upload
curl -F "file=@/path/to/video.mp4" http://your-host-or-domain/api/videos

# Poll for status
curl http://your-host-or-domain/api/videos/3 | jq
```

## HLS Verification

```bash
# Master playlist
curl -I http://your-host-or-domain/storage/videos/3/hls/master.m3u8
curl -s http://your-host-or-domain/storage/videos/3/hls/master.m3u8 | head -20

# Variant playlist
curl -s http://your-host-or-domain/storage/videos/3/hls/720p/stream.m3u8 | head -20

# Segment file
SEG=$(curl -s http://your-host-or-domain/storage/videos/3/hls/720p/stream.m3u8 | grep -m1 -Eo 'seg_[0-9]+\.ts')
curl -I http://your-host-or-domain/storage/videos/3/hls/720p/$SEG
```

Player testing:
- Paste the master URL into the hls.js demo: https://hls-js.netlify.app/demo
- Use VLC (Open Network Stream) or Safari

## Development & Operations

### Rebuild and deploy new code

```bash
docker compose build --no-cache app worker
docker compose up -d app worker
docker compose exec app php artisan config:clear
docker compose exec app php artisan route:clear
docker compose exec app php artisan view:clear
```

### Common issues

- **Permission denied writing HLS**
  - Fix host permissions for bind mount:
    ```bash
    sudo chown -R 33:33 /srv/vod/storage/videos
    sudo chmod -R ug+rwX /srv/vod/storage/videos
    ```

- **MySQL failing to start / corrupt init**
  - Remove invalid args and re-init the volume if necessary:
    ```bash
    docker compose stop app worker db
    docker rm -f vod_db
    docker volume rm vod-app_db_data
    docker compose up -d db
    ```

- **404 on HLS URLs**
  - Ensure files exist and Nginx serves the host path:
    ```bash
    ls -R /srv/vod/storage/videos/3/hls | head -50
    sudo nginx -t && sudo systemctl reload nginx
    ```

- **Worker restarting**
  - Usually due to DB not yet healthy; check `docker logs vod_worker` and `vod_db`.

## Configuration Reference

- Key env vars (see `docker-compose.yml`):
  - **APP_URL**: e.g., `http://your-host-or-domain`
  - **APP_KEY**: set with `php artisan key:generate --show`
  - **DB_DATABASE / DB_USERNAME / DB_PASSWORD**
  - **QUEUE_CONNECTION=redis**, **REDIS_HOST=redis**
  - **FILESYSTEM_DISK=local** (videos served via Nginx alias)

- PHP settings: `docker/php/conf.d/laravel.ini` (uploads up to ~2GB, opcache enabled)

- Nginx (host): `docker/nginx/host-nginx.conf` — serves `/storage/videos/**` from `/srv/vod/storage/videos/`

## Internals

- Uploads stored to `storage/app/videos/{id}/source.mp4`
- `TranscodeVideo` job uses FFmpeg to create HLS variants (`1080p, 720p, 480p, 360p`) and writes a `master.m3u8`
- Public URLs expose `/storage/videos/{id}/hls/...` via host Nginx alias to the bind mount

## License

This project is open-sourced software licensed under the MIT license.

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
