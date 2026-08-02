<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Thin PDO wrapper. Every query goes through prepare/execute with bound
 * parameters — there is no string-interpolation path into SQL anywhere in
 * this class, which is what keeps the injection surface at zero.
 */
final class Database
{
    private static ?self $instance = null;

    private ?PDO $pdo = null;

    private int $transactionDepth = 0;

    private function __construct(private readonly array $config)
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(Config::get('database', []));
    }

    /** Reset the singleton — used by tests and by the queue worker between jobs. */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $this->config['host'] ?? '127.0.0.1',
            (int) ($this->config['port'] ?? 3306),
            $this->config['database'] ?? '',
            $this->config['charset'] ?? 'utf8mb4',
        );

        try {
            $this->pdo = new PDO($dsn, $this->config['username'] ?? 'root', $this->config['password'] ?? '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }

        return $this->pdo;
    }

    public function run(string $sql, array $bindings = []): PDOStatement
    {
        try {
            $statement = $this->pdo()->prepare($sql);
            $statement->execute($this->normalise($bindings));

            return $statement;
        } catch (PDOException $e) {
            /*
             * The queue worker is a long-lived process that idles between
             * jobs. MySQL closes idle connections after wait_timeout (8 hours
             * here), and the next query then dies with "server has gone away".
             * Reconnect and retry once rather than crashing the worker.
             *
             * Never retried inside a transaction: the server discards the
             * whole transaction when the connection drops, so replaying one
             * statement on a fresh connection would commit a fragment of it.
             */
            if ($this->transactionDepth > 0 || ! $this->isConnectionLost($e)) {
                throw $e;
            }

            $this->disconnect();

            $statement = $this->pdo()->prepare($sql);
            $statement->execute($this->normalise($bindings));

            return $statement;
        }
    }

    /** Drop the handle so the next query dials a fresh connection. */
    public function disconnect(): void
    {
        $this->pdo              = null;
        $this->transactionDepth = 0;
    }

    /** True when the failure means the link died, not that the SQL was bad. */
    private function isConnectionLost(PDOException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // 2006 = server has gone away, 2013 = lost connection during query.
        if (in_array($driverCode, [2006, 2013], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        foreach ([
            'server has gone away',
            'lost connection',
            'error while sending',
            'broken pipe',
            'no connection to the server',
            'connection was killed',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function selectOne(string $sql, array $bindings = []): ?array
    {
        $row = $this->run($sql, $bindings)->fetch();

        return $row === false ? null : $row;
    }

    public function select(string $sql, array $bindings = []): array
    {
        return $this->run($sql, $bindings)->fetchAll();
    }

    public function scalar(string $sql, array $bindings = []): mixed
    {
        $value = $this->run($sql, $bindings)->fetchColumn();

        return $value === false ? null : $value;
    }

    public function statement(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    public function insert(string $table, array $data): int
    {
        $columns      = array_keys($data);
        $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $this->guardIdentifier($table),
            implode(', ', array_map(fn (string $c): string => '`' . $this->guardIdentifier($c) . '`', $columns)),
            implode(', ', $placeholders),
        );

        $this->run($sql, $data);

        return (int) $this->pdo()->lastInsertId();
    }

    public function update(string $table, array $data, array $where): int
    {
        $sets   = [];
        $params = [];

        foreach ($data as $column => $value) {
            $sets[]                 = sprintf('`%s` = :set_%s', $this->guardIdentifier($column), $column);
            $params['set_' . $column] = $value;
        }

        $conditions = [];
        foreach ($where as $column => $value) {
            $conditions[]              = sprintf('`%s` = :where_%s', $this->guardIdentifier($column), $column);
            $params['where_' . $column] = $value;
        }

        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE %s',
            $this->guardIdentifier($table),
            implode(', ', $sets),
            implode(' AND ', $conditions),
        );

        return $this->statement($sql, $params);
    }

    public function delete(string $table, array $where): int
    {
        $conditions = [];
        foreach ($where as $column => $value) {
            $conditions[] = sprintf('`%s` = :%s', $this->guardIdentifier($column), $column);
        }

        $sql = sprintf(
            'DELETE FROM `%s` WHERE %s',
            $this->guardIdentifier($table),
            implode(' AND ', $conditions),
        );

        return $this->statement($sql, $where);
    }

    /**
     * Nestable transactions. MySQL has no real nesting, so inner levels use
     * SAVEPOINTs and only the outermost commit actually commits.
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        if ($this->transactionDepth === 0) {
            $this->pdo()->beginTransaction();
        } else {
            $this->pdo()->exec('SAVEPOINT trans' . $this->transactionDepth);
        }

        $this->transactionDepth++;
    }

    public function commit(): void
    {
        if ($this->transactionDepth === 0) {
            return;
        }

        $this->transactionDepth--;

        if ($this->transactionDepth === 0) {
            $this->pdo()->commit();
        } else {
            $this->pdo()->exec('RELEASE SAVEPOINT trans' . $this->transactionDepth);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactionDepth === 0) {
            return;
        }

        $this->transactionDepth--;

        if ($this->transactionDepth === 0) {
            $this->pdo()->rollBack();
        } else {
            $this->pdo()->exec('ROLLBACK TO SAVEPOINT trans' . $this->transactionDepth);
        }
    }

    /**
     * Booleans must become ints for MySQL, and DateTimeInterface becomes a
     * string, otherwise PDO binds them as empty strings.
     */
    private function normalise(array $bindings): array
    {
        foreach ($bindings as $key => $value) {
            if (is_bool($value)) {
                $bindings[$key] = $value ? 1 : 0;
            } elseif ($value instanceof \DateTimeInterface) {
                $bindings[$key] = $value->format('Y-m-d H:i:s');
            } elseif (is_array($value)) {
                $bindings[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $bindings;
    }

    /**
     * Table/column names can never be parameterised, so anything reaching an
     * identifier position must match a strict whitelist pattern.
     */
    private function guardIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) !== 1) {
            throw new RuntimeException("Unsafe SQL identifier: {$identifier}");
        }

        return $identifier;
    }
}
