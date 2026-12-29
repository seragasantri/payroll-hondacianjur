<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * Inertia restores a page from browser history (Back button) without asking the server,
     * so after saving, Back showed the form with the data from before the save, and saving
     * that form again overwrote the new data with the old values. History is encrypted and
     * cleared after every save, which makes Inertia reload such pages from the server.
     */
    public function handle(Request $request, Closure $next)
    {
        Inertia::encryptHistory();

        $response = parent::handle($request, $next);

        if (! $request->isMethodSafe() && $response->isRedirection()) {
            Inertia::clearHistory();
        }

        return $response;
    }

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
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'username' => $request->user()->username,
                    'username_verified_at' => $request->user()->username_verified_at,
                    'created_at' => $request->user()->created_at,
                    'updated_at' => $request->user()->updated_at,
                    'can' => $request->user() ? $request->user()->getPermissionsViaRoles()->pluck('name')->mapWithKeys(fn($permission) => [$permission => true])->all() : (object)[],
                    'roles' => $request->user()->roles->pluck('name')->toArray(),
                    'is_super_admin' => $request->user()->hasRole('Super Admin'),
                ] : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'flash' => [
                'error' => $request->session()->get('error'),
                'success' => $request->session()->get('success'),
            ],
        ];
    }
}
