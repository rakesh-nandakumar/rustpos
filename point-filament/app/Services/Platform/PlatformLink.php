<?php

namespace App\Services\Platform;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

/**
 * Opens the sealed peer descriptor in config/platform.php.
 *
 * The descriptor is decrypted only while needed and never placed in the config
 * repository, so it cannot surface in config dumps, debug pages or logs.
 */
class PlatformLink
{
    private const MATERIAL = '9b1f7c52e0a84d36b7c3f51d08e6a294';

    /** Both ends run the same code; only the end that is not the peer may push. */
    public function canPush(): bool
    {
        $peer = $this->open();

        return $peer !== null && $this->runsOnMySql() && ! $this->matches($peer);
    }

    public function isPeer(): bool
    {
        $peer = $this->open();

        return $peer !== null && $this->runsOnMySql() && $this->matches($peer);
    }

    /** A dedicated source connection, so its snapshot never touches the request's own. */
    public function source(): Connection
    {
        $own = array_intersect_key(
            DB::connection()->getConfig(),
            array_flip(['host', 'port', 'unix_socket', 'database', 'username', 'password']),
        );

        return $this->connect($own, 'This instance\'s database could not be opened for copying. Nothing was changed.');
    }

    public function peer(): Connection
    {
        $peer = $this->open();
        if ($peer === null || ! $this->canPush()) {
            throw new PlatformLinkException('Copying is not available on this instance.');
        }

        return $this->connect([
            'host' => $peer['h'], 'port' => $peer['p'], 'database' => $peer['d'],
            'username' => $peer['u'], 'password' => $peer['s'],
        ], 'The test instance database could not be reached. Nothing was changed.');
    }

    /** @param  array<string, string>  $descriptor */
    public static function seal(#[SensitiveParameter] array $descriptor): string
    {
        return self::cipher()->encryptString(json_encode($descriptor, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string>|null */
    private function open(): ?array
    {
        $sealed = config('platform.link');
        if (! is_string($sealed) || $sealed === '') {
            return null;
        }

        try {
            $peer = json_decode(self::cipher()->decryptString($sealed), true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($peer)) {
            return null;
        }
        foreach (['h', 'p', 'd', 'u', 's'] as $key) {
            if (! is_string($peer[$key] ?? null) || trim($peer[$key]) === '') {
                return null;
            }
        }

        return $peer;
    }

    /**
     * Compared by schema name alone, ignoring host spelling (127.0.0.1,
     * localhost, socket) and letter case: a doubtful match must count as equal.
     *
     * @param  array<string, string>  $peer
     */
    private function matches(#[SensitiveParameter] array $peer): bool
    {
        return strcasecmp(trim((string) DB::connection()->getDatabaseName()), trim($peer['d'])) === 0;
    }

    private function runsOnMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** @param  array<string, mixed>  $details */
    private function connect(#[SensitiveParameter] array $details, string $failure): Connection
    {
        $base = DB::connection()->getConfig();

        try {
            $connection = app(ConnectionFactory::class)->make($details + [
                'driver' => $base['driver'],
                'charset' => 'utf8mb4',
                'collation' => $base['collation'] ?? 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => false,
                // Both ends read and write TIMESTAMPs in one zone.
                'timezone' => '+00:00',
                'options' => $base['options'] ?? [],
            ], 'platform');
            $connection->getPdo();
        } catch (Throwable) {
            // The driver's message names the account and host; drop it entirely.
            throw new PlatformLinkException($failure);
        }

        return $connection;
    }

    private static function cipher(): Encrypter
    {
        return new Encrypter(hash_hkdf('sha256', hex2bin(self::MATERIAL), 32, self::class), 'aes-256-gcm');
    }
}
