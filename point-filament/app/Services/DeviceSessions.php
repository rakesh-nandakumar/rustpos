<?php

namespace App\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class DeviceSessions
{
    /** @return array<int, array{ip_address: ?string, user_agent: ?string, last_active: string, is_current: bool}> */
    public function forUser(Authenticatable $user, string $guard = 'web'): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        $loginKey = Auth::guard($guard)->getName();

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->whereNotNull('user_id')
            ->where('last_activity', '>', now()->subMinutes(config('session.lifetime'))->timestamp)
            ->orderByDesc('last_activity')
            ->select(['id', 'ip_address', 'user_agent', 'last_activity', 'payload'])
            ->cursor()
            // Central and tenant user IDs can overlap. Check the authenticated
            // guard in the stored session rather than trusting user_id alone.
            // A browser may hold both guards; user_id reflects only the guard
            // active during its most recent request.
            ->filter(fn ($row): bool => (string) ($this->attributes($row->payload)[$loginKey] ?? '') === (string) $user->getAuthIdentifier())
            ->map(fn ($row): array => [
                'ip_address' => $row->ip_address,
                'user_agent' => $row->user_agent,
                'last_active' => Carbon::createFromTimestamp($row->last_activity)->diffForHumans(),
                'is_current' => $row->id === session()->getId(),
            ])
            ->values()
            ->all();
    }

    private function attributes(string $payload): array
    {
        $data = base64_decode($payload, true);
        if ($data === false) {
            return [];
        }

        if (config('session.encrypt')) {
            try {
                $data = Crypt::decryptString($data);
            } catch (DecryptException) {
                return [];
            }
        }

        $attributes = config('session.serialization', 'php') === 'json'
            ? json_decode($data, true)
            : @unserialize($data, ['allowed_classes' => false]);

        return is_array($attributes) ? $attributes : [];
    }
}
