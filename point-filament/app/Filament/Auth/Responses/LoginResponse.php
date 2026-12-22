<?php

namespace App\Filament\Auth\Responses;

use App\Models\User;
use App\Services\UserLanding;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as Responsable;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Where a successful sign-in lands when nothing was "intended".
 *
 * Filament's stock response falls back to `Filament::getUrl()`, which is
 * `url($panel->getPath())` — and under path tenancy the tenant panel's path
 * is the literal string "{workspace}/app", so the redirect went to
 * "/%7Bworkspace%7D/app" and IdentifyTenant 404'd it as an unknown
 * workspace. The one login that always arrives without an intended URL is
 * the one straight after a logout (which just invalidated the session), so
 * "sign out, sign back in, page not found" was the everyday symptom.
 *
 * The workspace-aware landing comes from {@see UserLanding} (the dashboard,
 * or the first module the user may open — resolved through the route helper,
 * which IdentifyTenant's URL::defaults() back-fills). Any other panel keeps
 * Filament's own fallback.
 */
class LoginResponse implements Responsable
{
    public function toResponse($request): RedirectResponse | Redirector
    {
        return redirect()->to(static::homeUrl());
    }

    /**
     * The panel home for the signed-in user, safe to redirect to in every
     * tenancy mode.
     */
    public static function homeUrl(): string
    {
        $user = Filament::auth()->user();

        if ($user instanceof User && Filament::getCurrentOrDefaultPanel()->getId() === 'app') {
            return UserLanding::urlFor($user);
        }

        return Filament::getUrl() ?? url('/');
    }
}
