<?php

use App\Http\Controllers\VideoController;
use Illuminate\Support\Facades\Route;

Route::post('/videos', [VideoController::class, 'store']);      // upload + enqueue
Route::get('/videos/{video}', [VideoController::class, 'show']); // status + playback URL
