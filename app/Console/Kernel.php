<?php

declare(strict_types=1);

namespace App\Console;

use App\Auth\PasswordHasher;
use App\Core\Config;
use App\Core\Database;
use App\Core\Migrator;
use App\Queue\Worker;
use App\Services\MediaTypes;
use App\Services\StorageFactory;
use PDO;
use Throwable;

final class Kernel
{
    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? 'help';
        $args    = array_slice($argv, 1);
        $flags   = $this->parseFlags($args);
        $args    = array_values(array_filter($args, static fn (string $a): bool => ! str_starts_with($a, '--')));

        try {
            return match ($command) {
                'key:generate'     => $this->keyGenerate(),
                'db:create'        => $this->dbCreate(),
                'migrate'          => $this->migrate(isset($flags['fresh'])),
                'migrate:rollback' => $this->rollback(),
                'migrate:status'   => $this->status(),
                'user:create'      => $this->userCreate($args),
                'queue:work'       => $this->queueWork($flags),
                'queue:retry'      => $this->queueRetry($args),
                'storage:link'     => $this->storageLink(),
                'uploads:gc'       => $this->uploadsGc(),
                'trash:purge'      => $this->trashPurge(),
                'maintenance:run'  => $this->maintenanceRun(),
                'media:reprocess'  => $this->mediaReprocess($flags),
                'doctor'           => $this->doctor(),
                'help', '--help'   => $this->help(),
                default            => $this->unknown($command),
            };
        } catch (Throwable $e) {
            $this->line('');
            $this->error($e->getMessage());

            if (Config::get('app.debug', false)) {
                $this->line($e->getFile() . ':' . $e->getLine());
                $this->line($e->getTraceAsString());
            }

            return 1;
        }
    }

    private function keyGenerate(): int
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $file   = base_path('.env');

        if (! is_file($file)) {
            if (! is_file(base_path('.env.example'))) {
                $this->error('No .env or .env.example found.');

                return 1;
            }
            copy(base_path('.env.example'), $file);
            $this->info('Created .env from .env.example');
        }

        $contents = (string) file_get_contents($file);

        $contents = preg_match('/^JWT_SECRET=.*$/m', $contents) === 1
            ? preg_replace('/^JWT_SECRET=.*$/m', 'JWT_SECRET=' . $secret, $contents)
            : rtrim($contents) . PHP_EOL . 'JWT_SECRET=' . $secret . PHP_EOL;

        file_put_contents($file, (string) $contents);
        $this->info('JWT_SECRET written to .env');

        return 0;
    }

    /**
     * Create the schema itself. The database name cannot be a bound parameter,
     * so it is whitelisted against a strict pattern first.
     */
    private function dbCreate(): int
    {
        $config = Config::get('database', []);
        $name   = (string) ($config['database'] ?? '');

        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            $this->error("Refusing to create database with unsafe name: {$name}");

            return 1;
        }

        $dsn = sprintf('mysql:host=%s;port=%d', $config['host'] ?? '127.0.0.1', (int) ($config['port'] ?? 3306));
        $pdo = new PDO($dsn, $config['username'] ?? 'root', $config['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->info("Database `{$name}` is ready.");

        return 0;
    }

    private function migrate(bool $fresh): int
    {
        $db = Database::instance();

        if ($fresh) {
            $this->warn('--fresh drops every table in the database.');
            $db->statement('SET FOREIGN_KEY_CHECKS = 0');

            foreach ($db->select('SHOW TABLES') as $row) {
                $table = (string) array_values($row)[0];
                // Table name comes from SHOW TABLES, not user input, but keep
                // the identifier guard consistent with the rest of the code.
                if (preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $db->statement("DROP TABLE IF EXISTS `{$table}`");
                    $this->line("  dropped {$table}");
                }
            }

            $db->statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        $ran = (new Migrator($db, base_path('database/migrations')))->up();

        if ($ran === []) {
            $this->info('Nothing to migrate.');

            return 0;
        }

        foreach ($ran as $name) {
            $this->line('  migrated ' . $name);
        }

        $this->info(count($ran) . ' migration(s) applied.');

        return 0;
    }

    private function rollback(): int
    {
        $back = (new Migrator(Database::instance(), base_path('database/migrations')))->rollback();

        if ($back === []) {
            $this->info('Nothing to roll back.');

            return 0;
        }

        foreach ($back as $name) {
            $this->line('  rolled back ' . $name);
        }

        return 0;
    }

    private function status(): int
    {
        foreach ((new Migrator(Database::instance(), base_path('database/migrations')))->status() as $row) {
            $this->line(sprintf('  [%s] %s', $row['applied'] ? 'x' : ' ', $row['migration']));
        }

        return 0;
    }

    /** @param list<string> $args */
    private function userCreate(array $args): int
    {
        [$email, $password, $role] = array_pad($args, 3, null);

        if ($email === null || $password === null) {
            $this->error('Usage: php bin/console user:create <email> <password> [role]');

            return 1;
        }

        $role = $role ?? 'photographer';
        $db   = Database::instance();

        $roleRow = $db->selectOne('SELECT id FROM roles WHERE slug = :slug', ['slug' => $role]);

        if ($roleRow === null) {
            $this->error("Unknown role '{$role}'. Run migrations first.");

            return 1;
        }

        if ($db->selectOne('SELECT id FROM users WHERE email = :email', ['email' => $email]) !== null) {
            $this->error("A user with email {$email} already exists.");

            return 1;
        }

        $id = $db->insert('users', [
            'name'          => explode('@', $email)[0],
            'email'         => $email,
            'password_hash' => PasswordHasher::hash($password),
            'role_id'       => (int) $roleRow['id'],
            'status'        => 'active',
            'email_verified_at' => gmdate('Y-m-d H:i:s'),
            // 0 = inherit the role default from config/storage.php.
            'storage_quota' => 0,
            'created_at'    => gmdate('Y-m-d H:i:s'),
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ]);

        $this->info("Created user #{$id} ({$email}) with role {$role}.");

        return 0;
    }

    private function queueWork(array $flags): int
    {
        $queues = isset($flags['queue']) && is_string($flags['queue'])
            ? array_values(array_filter(array_map('trim', explode(',', $flags['queue']))))
            : (array) Config::get('queue.queues', ['default']);

        $worker = new Worker($queues);

        $this->info('Worker started on: ' . implode(', ', $queues));

        return $worker->run(once: isset($flags['once']));
    }

    /** @param list<string> $args */
    private function queueRetry(array $args): int
    {
        $db     = Database::instance();
        $target = $args[0] ?? 'all';

        $rows = $target === 'all'
            ? $db->select('SELECT * FROM failed_jobs')
            : $db->select('SELECT * FROM failed_jobs WHERE id = :id', ['id' => (int) $target]);

        if ($rows === []) {
            $this->info('No failed jobs to retry.');

            return 0;
        }

        foreach ($rows as $row) {
            $db->insert('jobs', [
                'queue'        => $row['queue'],
                'job'          => $row['job'],
                'payload'      => $row['payload'],
                'attempts'     => 0,
                'available_at' => gmdate('Y-m-d H:i:s'),
                'created_at'   => gmdate('Y-m-d H:i:s'),
            ]);
            $db->delete('failed_jobs', ['id' => (int) $row['id']]);
        }

        $this->info('Requeued ' . count($rows) . ' job(s).');

        return 0;
    }

    /**
     * Mirror storage/public into public/storage. Windows needs elevation for
     * symlinks, so fall back to a junction, then to a plain directory.
     */
    private function storageLink(): int
    {
        $target = storage_path('public');
        $link   = base_path('public/storage');

        if (! is_dir($target)) {
            mkdir($target, 0775, true);
        }

        if (is_link($link) || is_dir($link)) {
            $this->info('public/storage already exists.');

            return 0;
        }

        if (@symlink($target, $link)) {
            $this->info('Symlinked public/storage -> storage/public');

            return 0;
        }

        // mklink /J needs no elevation and behaves like a symlink for reads.
        exec(sprintf('mklink /J "%s" "%s"', $link, $target), $out, $code);

        if ($code === 0) {
            $this->info('Created junction public/storage -> storage/public');

            return 0;
        }

        $this->warn('Could not link; falling back to a real directory.');
        $this->warn('Set STORAGE_DRIVER=spaces, or re-run this in an elevated shell.');
        mkdir($link, 0775, true);

        return 0;
    }

    private function uploadsGc(): int
    {
        $db      = Database::instance();
        $stale   = (int) Config::get('storage.chunks.stale_after', 86400);
        $cutoff  = gmdate('Y-m-d H:i:s', time() - $stale);
        $removed = 0;

        $sessions = $db->select(
            "SELECT id, upload_id FROM upload_sessions WHERE status IN ('pending','uploading') AND updated_at < :cutoff",
            ['cutoff' => $cutoff],
        );

        foreach ($sessions as $session) {
            $dir = Config::get('storage.chunks.path') . DIRECTORY_SEPARATOR . $session['upload_id'];

            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }

            $db->update('upload_sessions', ['status' => 'expired', 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $session['id']]);
            $removed++;
        }

        $this->info("Expired {$removed} stale upload session(s).");

        return 0;
    }

    /**
     * The 30-day recycle bin promise: photos trashed longer than the
     * retention window are permanently purged (row + every stored object).
     */
    private function trashPurge(): int
    {
        $days   = (int) env('TRASH_RETENTION_DAYS', 30);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $db     = Database::instance();

        $rows = $db->select(
            'SELECT id FROM photos WHERE deleted_at IS NOT NULL AND deleted_at < :cutoff LIMIT 500',
            ['cutoff' => $cutoff],
        );

        foreach ($rows as $row) {
            \App\Models\Photo::purge((int) $row['id']);
        }

        $this->info('Purged ' . count($rows) . " photo(s) trashed more than {$days} days ago.");

        return 0;
    }

    /**
     * Re-run the media pipeline over existing photos — needed whenever the
     * derivative ladder in config/media.php changes, since older photos were
     * processed under the old rules.
     *
     * --missing-small only touches photos that lack an aspect-preserving
     * rendition, which is the common case after adding a size.
     */
    private function mediaReprocess(array $flags): int
    {
        $db = Database::instance();

        if (isset($flags['missing-small'])) {
            $rows = $db->select(
                "SELECT p.id FROM photos p
                 WHERE p.deleted_at IS NULL
                   AND p.kind <> 'video'
                   AND NOT EXISTS (
                       SELECT 1 FROM photo_derivatives d
                       WHERE d.photo_id = p.id AND d.name <> 'thumb'
                   )"
            );

            $this->info(count($rows) . ' photo(s) have only the square thumbnail.');
        } else {
            $rows = $db->select('SELECT id FROM photos WHERE deleted_at IS NULL');
        }

        foreach ($rows as $row) {
            \App\Models\Photo::update((int) $row['id'], ['status' => 'pending', 'processing_error' => null]);
            \App\Queue\Queue::push(\App\Queue\Jobs\ProcessMedia::class, ['photo_id' => (int) $row['id']]);
        }

        $this->info('Queued ' . count($rows) . ' photo(s) for reprocessing.');
        $this->line('  Run `php bin/console queue:work` if a worker is not already running.');

        return 0;
    }

    /** One entry point for the scheduled task: chunk GC + trash purge. */
    private function maintenanceRun(): int
    {
        $this->uploadsGc();
        $this->trashPurge();

        // Expired share links keep their rows (audit), nothing to clean.
        $this->info('Maintenance complete.');

        return 0;
    }

    /** Verify every external dependency the media pipeline relies on. */
    private function doctor(): int
    {
        $ok = true;

        $this->line('');
        $this->line('PHP');
        $this->line('  version      ' . PHP_VERSION);

        foreach (['pdo_mysql', 'exif', 'fileinfo', 'curl', 'gd', 'json', 'zip', 'openssl'] as $ext) {
            $loaded = extension_loaded($ext);
            $ok     = $ok && $loaded;
            $this->line(sprintf('  %-12s %s', $ext, $loaded ? 'ok' : 'MISSING'));
        }

        $this->line('');
        $this->line('Database');

        try {
            $version = Database::instance()->scalar('SELECT VERSION()');
            $this->line('  server       ' . $version);

            $tables = (int) Database::instance()->scalar(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $this->line('  tables       ' . $tables);
        } catch (Throwable $e) {
            $ok = false;
            $this->line('  connection   FAILED: ' . $e->getMessage());
        }

        $this->line('');
        $this->line('Binaries');

        foreach (['magick', 'ffmpeg', 'ffprobe'] as $name) {
            $bin     = (string) Config::get('media.bin.' . $name, $name);
            $version = MediaTypes::probeBinary($bin);

            if ($version === null) {
                $ok = false;
                $this->line(sprintf('  %-12s NOT RUNNABLE (%s)', $name, $bin));
            } else {
                $this->line(sprintf('  %-12s %s', $name, $version));
            }
        }

        // The single most dangerous misconfiguration on Windows.
        $magick = strtolower((string) Config::get('media.bin.magick', ''));
        if (str_contains($magick, 'system32') || basename($magick) === 'convert.exe') {
            $ok = false;
            $this->error('  MAGICK_BIN points at Windows convert.exe, not ImageMagick. Fix this before uploading.');
        }

        $this->line('');
        $this->line('Storage');
        $driver = (string) Config::get('storage.driver', 'local');
        $this->line('  driver       ' . $driver);

        try {
            $store = StorageFactory::make();
            $probe = 'health/' . bin2hex(random_bytes(6)) . '.txt';
            $store->put($probe, 'ok', 'text/plain', false);
            $exists = $store->exists($probe);
            $store->delete($probe);
            $this->line('  read/write   ' . ($exists ? 'ok' : 'FAILED'));
            $ok = $ok && $exists;
        } catch (Throwable $e) {
            $ok = false;
            $this->line('  read/write   FAILED: ' . $e->getMessage());
        }

        foreach (['storage/logs', 'storage/chunks', 'storage/tmp'] as $dir) {
            $writable = is_writable(base_path($dir));
            $ok       = $ok && $writable;
            $this->line(sprintf('  %-12s %s', basename($dir), $writable ? 'writable' : 'NOT WRITABLE'));
        }

        $this->line('');
        $this->line('Config');
        $secret = (string) Config::get('app.jwt.secret', '');
        if ($secret === '' || strlen($secret) < 32) {
            $ok = false;
            $this->error('  JWT_SECRET is missing or too short. Run: php bin/console key:generate');
        } else {
            $this->line('  JWT_SECRET   ok');
        }

        $this->line('');
        $ok ? $this->info('All checks passed.') : $this->error('Some checks failed (see above).');

        return $ok ? 0 : 1;
    }

    private function help(): int
    {
        $this->line('');
        $this->line('  app.photos.mv console');
        $this->line('');

        foreach ([
            'key:generate'     => 'Generate JWT_SECRET into .env',
            'db:create'        => 'Create the configured database',
            'migrate'          => 'Run pending migrations (--fresh drops all tables first)',
            'migrate:rollback' => 'Roll back the last batch',
            'migrate:status'   => 'Show which migrations have run',
            'user:create'      => '<email> <password> [role]',
            'queue:work'       => 'Process queued jobs (--queue=media --once)',
            'queue:retry'      => '[id|all] Requeue failed jobs',
            'storage:link'     => 'Link public/storage -> storage/public',
            'uploads:gc'       => 'Expire abandoned chunked uploads',
            'trash:purge'      => 'Permanently delete photos trashed >30 days ago',
            'maintenance:run'  => 'uploads:gc + trash:purge (schedule this daily)',
            'media:reprocess'  => 'Rebuild derivatives (--missing-small for only the gaps)',
            'doctor'           => 'Verify PHP, DB, binaries and storage',
        ] as $name => $description) {
            $this->line(sprintf('  %-18s %s', $name, $description));
        }

        $this->line('');

        return 0;
    }

    private function unknown(string $command): int
    {
        $this->error("Unknown command: {$command}");
        $this->help();

        return 1;
    }

    /** @return array<string,string|bool> */
    private function parseFlags(array $args): array
    {
        $flags = [];

        foreach ($args as $arg) {
            if (! str_starts_with($arg, '--')) {
                continue;
            }

            $body = substr($arg, 2);

            if (str_contains($body, '=')) {
                [$key, $value] = explode('=', $body, 2);
                $flags[$key]   = $value;
            } else {
                $flags[$body] = true;
            }
        }

        return $flags;
    }

    private function line(string $message): void
    {
        fwrite(STDOUT, $message . PHP_EOL);
    }

    private function info(string $message): void
    {
        $this->line("\033[32m" . $message . "\033[0m");
    }

    private function warn(string $message): void
    {
        $this->line("\033[33m" . $message . "\033[0m");
    }

    private function error(string $message): void
    {
        fwrite(STDERR, "\033[31m" . $message . "\033[0m" . PHP_EOL);
    }
}
