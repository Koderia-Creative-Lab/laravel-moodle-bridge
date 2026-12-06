<?php

use Illuminate\Support\Facades\Route;
use KoderiaCreativeLab\MoodleBridge\Http\Controllers\MoodleOAuthController;

$prefix = trim((string) config('moodle.oauth.route_prefix', 'oauth/moodle'), '/');

Route::middleware('web')->group(function () use ($prefix) {
    Route::get("{$prefix}/authorize", [MoodleOAuthController::class, 'authorize'])
        ->name('moodle.oauth.authorize');
});

Route::post("{$prefix}/token", [MoodleOAuthController::class, 'token'])
    ->name('moodle.oauth.token');

Route::get("{$prefix}/userinfo", [MoodleOAuthController::class, 'userinfo'])
    ->name('moodle.oauth.userinfo');
