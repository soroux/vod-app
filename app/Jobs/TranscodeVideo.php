<?php
// app/Jobs/TranscodeVideo.php
namespace App\Jobs;

use App\Models\Video;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TranscodeVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 0; // allow long jobs, control at supervisor level
    public function __construct(
        public int $videoId,
    ) {}

    public function handle(): void
    {
        $video = Video::findOrFail($this->videoId);
        $disk = Storage::disk('videos');
        $baseDir = "videos/{$video->id}";
        $sourcePath = storage_path("app/{$baseDir}/source.mp4"); // local full path
        $hlsDir = storage_path("app/{$baseDir}/hls");

        if (!is_dir($hlsDir)) { mkdir($hlsDir, 0775, true); }
        foreach (['1080p','720p','480p','360p'] as $r) {
            if (!is_dir("{$hlsDir}/{$r}")) { mkdir("{$hlsDir}/{$r}", 0775, true); }
        }

        // Single-pass ladder using FFmpeg stream maps. 4s segments, keyframe-aligned.
        // Video bitrates tuned conservatively for VOD H.264; tweak as needed.
        // Audio AAC 128k across variants.
        $cmd = [
            'ffmpeg', '-y',
            '-i', $sourcePath,
            '-filter_complex',
            // scale and force keyframe alignment via GOP and scene detection reduction
            "[0:v]split=4[v1080][v720][v480][v360];" .
            "[v1080]scale=w=1920:h=1080:force_original_aspect_ratio=decrease:eval=frame,pad=ceil(iw/2)*2:ceil(ih/2)*2[v1080s];" .
            "[v720] scale=w=1280:h=720:force_original_aspect_ratio=decrease:eval=frame,pad=ceil(iw/2)*2:ceil(ih/2)*2[v720s];" .
            "[v480] scale=w=854:h=480:force_original_aspect_ratio=decrease:eval=frame,pad=ceil(iw/2)*2:ceil(ih/2)*2[v480s];" .
            "[v360] scale=w=640:h=360:force_original_aspect_ratio=decrease:eval=frame,pad=ceil(iw/2)*2:ceil(ih/2)*2[v360s]",
            // Map streams
            '-map', '[v1080s]', '-map', '0:a:0?',
            '-map', '[v720s]',  '-map', '0:a:0?',
            '-map', '[v480s]',  '-map', '0:a:0?',
            '-map', '[v360s]',  '-map', '0:a:0?',
            // Encoders & rate control
            '-c:v', 'libx264', '-profile:v', 'high', '-preset', 'veryfast', '-sc_threshold', '0',
            '-g', '96', '-keyint_min', '96', // 24 fps -> 4s GOP; adjust to 120 for 30 fps
            // Per-variant bitrates
            '-b:v:0', '5000k', '-maxrate:v:0', '5350k', '-bufsize:v:0', '7000k',
            '-b:v:1', '3000k', '-maxrate:v:1', '3210k', '-bufsize:v:1', '4200k',
            '-b:v:2', '1600k', '-maxrate:v:2', '1710k', '-bufsize:v:2', '2400k',
            '-b:v:3', '800k',  '-maxrate:v:3', '856k',  '-bufsize:v:3', '1200k',
            // Audio
            '-c:a', 'aac', '-ac', '2', '-ar', '48000',
            '-b:a:0', '128k', '-b:a:1', '128k', '-b:a:2', '128k', '-b:a:3', '128k',
            // HLS (TS) outputs per variant
            '-f', 'hls',
            '-hls_time', '4',
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_type', 'mpegts',
            '-hls_segment_filename', "{$hlsDir}/1080p/seg_%05d.ts",
            "{$hlsDir}/1080p/stream.m3u8",
            '-f', 'hls',
            '-hls_time', '4',
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_type', 'mpegts',
            '-hls_segment_filename', "{$hlsDir}/720p/seg_%05d.ts",
            "{$hlsDir}/720p/stream.m3u8",
            '-f', 'hls',
            '-hls_time', '4',
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_type', 'mpegts',
            '-hls_segment_filename', "{$hlsDir}/480p/seg_%05d.ts",
            "{$hlsDir}/480p/stream.m3u8",
            '-f', 'hls',
            '-hls_time', '4',
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_type', 'mpegts',
            '-hls_segment_filename', "{$hlsDir}/360p/seg_%05d.ts",
            "{$hlsDir}/360p/stream.m3u8",
        ];

        // Execute
        $cmdline = implode(' ', array_map('escapeshellarg', $cmd));
        $output = [];
        $exit = 0;
        exec($cmdline . ' 2>&1', $output, $exit);

        if ($exit !== 0) {
            $video->status = 'failed';
            $video->meta = ['error' => implode("\n", array_slice($output, -200))];
            $video->save();
            Log::error("FFmpeg failed for video {$this->videoId}", ['output' => $video->meta['error']]);
            return;
        }

        // Create master playlist with variant entries
        $master = "#EXTM3U\n#EXT-X-VERSION:3\n"
            . "#EXT-X-STREAM-INF:BANDWIDTH=5500000,RESOLUTION=1920x1080,CODECS=\"avc1.640028,mp4a.40.2\"\n1080p/stream.m3u8\n"
            . "#EXT-X-STREAM-INF:BANDWIDTH=3300000,RESOLUTION=1280x720,CODECS=\"avc1.64001F,mp4a.40.2\"\n720p/stream.m3u8\n"
            . "#EXT-X-STREAM-INF:BANDWIDTH=1760000,RESOLUTION=854x480,CODECS=\"avc1.4d401f,mp4a.40.2\"\n480p/stream.m3u8\n"
            . "#EXT-X-STREAM-INF:BANDWIDTH=880000,RESOLUTION=640x360,CODECS=\"avc1.4d401e,mp4a.40.2\"\n360p/stream.m3u8\n";
        file_put_contents("{$hlsDir}/master.m3u8", $master);

        $video->status = 'ready';
        $video->meta = [
            'variants' => ['1080p','720p','480p','360p'],
            'segment_duration' => 4,
            'packager' => 'ffmpeg hls',
        ];
        $video->save();
    }
}
