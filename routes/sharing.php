<?php

use App\Features\Calendar;
use App\Features\Sharing;
use App\Http\Controllers\Sharing\ShareController;
use Illuminate\Support\Facades\Route;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

// Personal calendar shares (spec §7, §22) — needs the calendar too.
Route::middleware(['auth', EnsureFeaturesAreActive::using(Calendar::class, Sharing::class)])->prefix('calendar/sharing')->name('calendar.sharing.')->group(function () {
    Route::get('/', [ShareController::class, 'index'])->name('index');
    Route::post('/', [ShareController::class, 'store'])->middleware('throttle:30,60')->name('store');
    Route::post('{share}/accept', [ShareController::class, 'accept'])->whereNumber('share')->name('accept');
    Route::post('{share}/decline', [ShareController::class, 'decline'])->whereNumber('share')->name('decline');
    Route::post('{share}/leave', [ShareController::class, 'leave'])->whereNumber('share')->name('leave');
    Route::delete('{share}', [ShareController::class, 'revoke'])->whereNumber('share')->name('revoke');
});
