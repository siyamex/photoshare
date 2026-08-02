<?php

declare(strict_types=1);

namespace App\Core;

/**
 * File-ordered forward/rollback migrator. Each migration file returns an
 * array with 'up' and 'down' closures receiving the Database instance.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
    ) {
    }

    private function ensureTable(): void
    {
        $this->db->statement(
            'CREATE TABLE IF NOT EXISTS `migrations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `migration` VARCHAR(191) NOT NULL,
                `batch` INT UNSIGNED NOT NULL,
                `ran_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `migrations_migration_unique` (`migration`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** @return list<string> names of applied migrations */
    public function up(): array
    {
        $this->ensureTable();

        $applied = $this->appliedNames();
        $batch   = ((int) $this->db->scalar('SELECT COALESCE(MAX(batch), 0) FROM `migrations`')) + 1;
        $ran     = [];

        foreach ($this->files() as $name => $path) {
            if (in_array($name, $applied, true)) {
                continue;
            }

            $migration = require $path;

            if (! is_array($migration) || ! isset($migration['up']) || ! is_callable($migration['up'])) {
                throw new \RuntimeException("Migration {$name} must return ['up' => fn, 'down' => fn].");
            }

            // DDL in MySQL is not transactional, so a failure mid-migration
            // leaves that one file half-applied — we surface it loudly rather
            // than recording it as done.
            ($migration['up'])($this->db);

            $this->db->insert('migrations', [
                'migration' => $name,
                'batch'     => $batch,
                'ran_at'    => gmdate('Y-m-d H:i:s'),
            ]);

            $ran[] = $name;
        }

        return $ran;
    }

    /** Roll back the most recent batch. @return list<string> */
    public function rollback(): array
    {
        $this->ensureTable();

        $batch = (int) $this->db->scalar('SELECT COALESCE(MAX(batch), 0) FROM `migrations`');

        if ($batch === 0) {
            return [];
        }

        $rows  = $this->db->select(
            'SELECT `migration` FROM `migrations` WHERE `batch` = :batch ORDER BY `id` DESC',
            ['batch' => $batch],
        );
        $files = $this->files();
        $back  = [];

        foreach ($rows as $row) {
            $name = $row['migration'];

            if (! isset($files[$name])) {
                continue;
            }

            $migration = require $files[$name];

            if (isset($migration['down']) && is_callable($migration['down'])) {
                ($migration['down'])($this->db);
            }

            $this->db->delete('migrations', ['migration' => $name]);
            $back[] = $name;
        }

        return $back;
    }

    public function status(): array
    {
        $this->ensureTable();

        $applied = $this->appliedNames();
        $rows    = [];

        foreach (array_keys($this->files()) as $name) {
            $rows[] = ['migration' => $name, 'applied' => in_array($name, $applied, true)];
        }

        return $rows;
    }

    /** @return array<string,string> migration name => absolute path */
    private function files(): array
    {
        $files = glob($this->directory . '/*.php') ?: [];
        sort($files, SORT_STRING);

        $map = [];
        foreach ($files as $file) {
            $map[basename($file, '.php')] = $file;
        }

        return $map;
    }

    /** @return list<string> */
    private function appliedNames(): array
    {
        return array_column($this->db->select('SELECT `migration` FROM `migrations`'), 'migration');
    }
}
