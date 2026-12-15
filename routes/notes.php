<?php

use App\Features\Notes;
use App\Http\Controllers\Notes\NoteController;
use Illuminate\Support\Facades\Route;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

// Notes (spec §27): private between sender and recipients, so every route is
// a 404 while the flag is off.
Route::middleware(['auth', EnsureFeaturesAreActive::using(Notes::class)])->group(function () {
    Route::get('notes', [NoteController::class, 'index'])->name('notes.index');
    Route::get('notes/new', [NoteController::class, 'create'])->name('notes.create');
    Route::post('notes', [NoteController::class, 'store'])->middleware('throttle:20,1')->name('notes.store');
    Route::delete('notes/{note}', [NoteController::class, 'destroy'])->whereNumber('note')->name('notes.destroy');

    Route::patch('notes/received/{copy}/keep', [NoteController::class, 'keep'])->whereNumber('copy')->name('notes.keep');
    Route::patch('notes/received/{copy}/unkeep', [NoteController::class, 'unkeep'])->whereNumber('copy')->name('notes.unkeep');
    Route::patch('notes/received/{copy}/dismiss', [NoteController::class, 'dismiss'])->whereNumber('copy')->name('notes.dismiss');
    Route::patch('notes/received/{copy}/restore', [NoteController::class, 'restore'])->whereNumber('copy')->name('notes.restore');
    Route::patch('notes/received/{copy}/heart', [NoteController::class, 'heart'])->whereNumber('copy')->name('notes.heart');
    Route::delete('notes/received/{copy}', [NoteController::class, 'forget'])->whereNumber('copy')->name('notes.forget');

    Route::patch('notes/alerts', [NoteController::class, 'alerts'])->name('notes.alerts');
    Route::post('notes/mutes', [NoteController::class, 'mute'])->name('notes.mute');
    Route::delete('notes/mutes/{muted}', [NoteController::class, 'unmute'])->whereNumber('muted')->name('notes.unmute');
});
