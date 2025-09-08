<?php
// app/Http/Controllers/VideoController.php
namespace App\Http\Controllers;

use App\Jobs\TranscodeVideo;
use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class VideoController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'file' => ['required','file','mimes:mp4','max:2048000'] // ~2GB (in MB)
        ]);

        $file = $request->file('file');
        $mime = $file->getMimeType();
        if ($mime !== 'video/mp4') {
            return response()->json(['message' => 'Only MP4 accepted'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $video = Video::create([
            'original_name' => $file->getClientOriginalName(),
            'size_bytes'    => $file->getSize(),
            'mime'          => $mime,
            'status'        => 'pending',
            'storage_path'  => '', // fill after ID known
            'meta'          => null,
        ]);

        $path = "videos/{$video->id}/source.mp4";
        Storage::disk('videos')->putFileAs("{$video->id}", $file, 'source.mp4');



        $video->storage_path = $path;
        $video->status = 'processing';
        $video->save();

        dispatch(new TranscodeVideo($video->id));

        return response()->json([
            'id' => (int)$video->id,
            'status' => $video->status,
            'source' => Storage::disk('videos')->url($path),
            'playback' => null,
        ], Response::HTTP_ACCEPTED);
    }

    public function show(Video $video)
    {
        $basePath = Storage::disk('videos')->url("{$video->id}");
        $payload = [
            'id' => (int)$video->id,
            'status' => $video->status,
            'meta' => $video->meta,
            'playback' => $video->status === 'ready'
                ? [
                    'master_m3u8' => "$basePath/hls/stream.m3u8",
                    // Web players often auto-detect; still exposing direct variants can help debugging:
                    'variants' => [
                        '1080p' => "$basePath/hls/1080p/stream.m3u8",
                        '720p'  => "$basePath/hls/720p/stream.m3u8",
                        '480p'  => "$basePath/hls/480p/stream.m3u8",
                        '360p'  => "$basePath/hls/360p/stream.m3u8",
                    ],
                ]
                : null,
        ];
        return response()->json($payload);
    }
}
