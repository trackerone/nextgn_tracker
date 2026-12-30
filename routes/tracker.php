<?php

declare(strict_types=1);

use App\Http\Controllers\AnnounceController;
use App\Http\Controllers\ScrapeController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:tracker-announce', 'tracker.validate-announce'])
    ->get('/announce/{passkey}', AnnounceController::class)
    ->name('announce');

Route::middleware(['throttle:tracker-scrape'])
    ->get('/scrape/{passkey}', ScrapeController::class)
    ->name('scrape');
