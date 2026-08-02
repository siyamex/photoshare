<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Support\Crypto;
use App\Support\Logger;
use Throwable;

/**
 * DB-backed runtime settings, editable in the admin panel. On boot they are
 * overlaid onto the in-memory Config, so the rest of the codebase keeps
 * reading config('...') and never knows whether a value came from .env or
 * the settings table. A DB value wins over .env only when it is non-empty.
 */
final class Settings
{
    /**
     * Whitelist of editable settings, grouped as the admin UI presents them.
     * 'config' is the dot-key each value overlays; 'secret' controls
     * encryption at rest and masking in API responses.
     *
     * @var array<string, array<string, array{config:string, secret?:bool, type?:string, options?:list<string>}>>
     */
    public const GROUPS = [
        'google' => [
            'client_id'     => ['config' => 'app.google.client_id'],
            'client_secret' => ['config' => 'app.google.client_secret', 'secret' => true],
            'redirect_uri'  => ['config' => 'app.google.redirect_uri'],
        ],
        'spaces' => [
            'driver'   => ['config' => 'storage.driver', 'type' => 'select', 'options' => ['local', 'spaces']],
            'key'      => ['config' => 'storage.spaces.key'],
            'secret'   => ['config' => 'storage.spaces.secret', 'secret' => true],
            'region'   => ['config' => 'storage.spaces.region'],
            'bucket'   => ['config' => 'storage.spaces.bucket'],
            'endpoint' => ['config' => 'storage.spaces.endpoint'],
            'cdn_url'  => ['config' => 'storage.spaces.cdn_url'],
        ],
        'mail' => [
            'host'         => ['config' => 'mail.host'],
            'port'         => ['config' => 'mail.port', 'type' => 'int'],
            'encryption'   => ['config' => 'mail.encryption', 'type' => 'select', 'options' => ['none', 'tls', 'ssl']],
            'username'     => ['config' => 'mail.username'],
            'password'     => ['config' => 'mail.password', 'secret' => true],
            'from_address' => ['config' => 'mail.from_address'],
            'from_name'    => ['config' => 'mail.from_name'],
        ],
    ];

    /**
     * Overlay stored settings onto Config. Failures are swallowed: the app
     * must still boot before the migration has run or when the DB is down.
     */
    public static function overlay(): void
    {
        try {
            $rows = Database::instance()->select('SELECT name, value, is_secret FROM settings');
        } catch (Throwable) {
            return;
        }

        $stored = [];

        foreach ($rows as $row) {
            $raw = $row['value'];

            if ($raw === null || $raw === '') {
                continue;
            }

            if ((int) $row['is_secret'] === 1) {
                $raw = Crypto::decrypt((string) $raw);

                if ($raw === null) {
                    Logger::warning('Undecryptable setting skipped (was JWT_SECRET rotated?).', ['name' => $row['name']]);
                    continue;
                }
            }

            $decoded = json_decode((string) $raw, true);
            $stored[(string) $row['name']] = $decoded;
        }

        foreach (self::GROUPS as $group => $fields) {
            foreach ($fields as $field => $meta) {
                $value = $stored["{$group}.{$field}"] ?? null;

                if ($value !== null && $value !== '') {
                    Config::set($meta['config'], $value);
                }
            }
        }
    }

    /**
     * Current values for the admin UI. Secrets are never returned — only a
     * boolean saying whether one is stored.
     */
    public static function forDisplay(): array
    {
        $out = [];

        foreach (self::GROUPS as $group => $fields) {
            foreach ($fields as $field => $meta) {
                if (! empty($meta['secret'])) {
                    $current = (string) Config::get($meta['config'], '');
                    $out[$group][$field]          = '';
                    $out[$group][$field . '_set'] = $current !== '';
                    continue;
                }

                $out[$group][$field] = Config::get($meta['config'], '');
            }
        }

        // Helpful computed value: the redirect URI Google Console must contain.
        $out['google']['computed_redirect'] =
            rtrim((string) Config::get('app.url', ''), '/') . '/auth/google/callback';

        return $out;
    }

    /**
     * Persist one group's values and overlay them immediately. Blank secrets
     * mean "keep what is stored"; everything else is written as given (a
     * blank non-secret clears the row so .env shows through again).
     */
    public static function save(string $group, array $values, ?int $userId = null): void
    {
        $fields = self::GROUPS[$group] ?? null;

        if ($fields === null) {
            throw HttpException::unprocessable("Unknown settings group '{$group}'.");
        }

        $db  = Database::instance();
        $now = gmdate('Y-m-d H:i:s');

        foreach ($fields as $field => $meta) {
            if (! array_key_exists($field, $values)) {
                continue;
            }

            $value  = $values[$field];
            $secret = ! empty($meta['secret']);

            if (($meta['type'] ?? '') === 'int' && $value !== '' && $value !== null) {
                $value = (int) $value;
            }

            if (($meta['type'] ?? '') === 'select'
                && $value !== ''
                && ! in_array((string) $value, $meta['options'] ?? [], true)) {
                throw HttpException::unprocessable("Invalid value for {$group}.{$field}.");
            }

            // A blank secret in the form means "unchanged".
            if ($secret && ($value === '' || $value === null)) {
                continue;
            }

            $stored = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($stored === false) {
                throw HttpException::unprocessable("Value for {$group}.{$field} is not storable.");
            }

            if ($secret) {
                $stored = Crypto::encrypt($stored);
            }

            $db->statement(
                'INSERT INTO settings (name, value, is_secret, updated_by, updated_at)
                 VALUES (:name, :value, :is_secret, :updated_by, :updated_at)
                 ON DUPLICATE KEY UPDATE
                    value = VALUES(value), is_secret = VALUES(is_secret),
                    updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                [
                    'name'       => "{$group}.{$field}",
                    'value'      => $stored,
                    'is_secret'  => $secret,
                    'updated_by' => $userId,
                    'updated_at' => $now,
                ],
            );

            if ($value !== '' && $value !== null) {
                Config::set($meta['config'], $value);
            }
        }

        // A driver change must invalidate the memoised storage instance.
        StorageFactory::swap(null);
    }
}
