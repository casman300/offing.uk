<?php

namespace App\Http\Middleware;

use App\Features\Barometer;
use App\Features\BirthdayEngine;
use App\Features\ConnectClaude;
use App\Features\Crews;
use App\Features\Notes;
use App\Features\Reminders;
use App\Features\Shipshape;
use App\Features\SignInDevices;
use App\Features\VcardImport;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Laravel\Pennant\Feature;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
                'isAdmin' => (bool) $request->user()?->isAdmin(),
            ],
            'features' => fn () => [
                'birthdayEngine' => $request->user() !== null && Feature::for($request->user())->active(BirthdayEngine::class),
                'vcardImport' => $request->user() !== null && Feature::for($request->user())->allAreActive([BirthdayEngine::class, VcardImport::class]),
                'reminders' => $request->user() !== null && Feature::for($request->user())->allAreActive([BirthdayEngine::class, Reminders::class]),
                'crews' => $request->user() !== null && Feature::for($request->user())->active(Crews::class),
                'shipshape' => $request->user() !== null && Feature::for($request->user())->active(Shipshape::class),
                'connectClaude' => $request->user() !== null && Feature::for($request->user())->active(ConnectClaude::class),
                'barometer' => $request->user() !== null && Feature::for($request->user())->active(Barometer::class),
                'signInDevices' => $request->user() !== null && Feature::for($request->user())->active(SignInDevices::class),
                'notes' => $request->user() !== null && Feature::for($request->user())->active(Notes::class),
            ],
            // The sidebar's new-note dot (spec §27): unseen, never a count that grows into a to-do pile.
            'notesUnseen' => fn () => $request->user() !== null && Feature::for($request->user())->active(Notes::class)
                && $request->user()->receivedNotes()->fresh()->whereNull('seen_at')->exists(),
            'flash' => fn () => [
                'status' => $request->session()->get('status'),
                'deleted' => $request->session()->get('deleted'),
                'feedUrl' => $request->session()->get('feedUrl'),
                // A copied crew invite link, shown once (only its hash is kept).
                'inviteUrl' => $request->session()->get('inviteUrl'),
                'logged' => $request->session()->get('logged'),
            ],
        ];
    }
}
