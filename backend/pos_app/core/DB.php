<?php
/**
 * PDO singleton (ERRMODE_EXCEPTION, utf8mb4, session time zone +00:00 = Africa/Accra).
 *
 * - Emulated prepares are ON so a named parameter may appear more than once in one
 *   statement. With mysqlnd on PHP 8.1+ integers still come back as PHP ints.
 *   DECIMAL columns come back as strings, which is what Money expects.
 * - transaction() is re-entrant: only the outermost call begins/commits, and only the
 *   outermost call retries on deadlock (1213) / lock wait timeout (1205).
 * - Queries slower than app.slow_query_ms are written to the slow-query log.
 */

declare(strict_types=1);

final class DB
{
    private static ?PDO $pdo = null;
    private static int $depth = 0;
    /** @var callable[] */
    private static array $afterCommit = [];

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = Config::get('db');
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $c['host'], (int) ($c['port'] ?? 3306), $c['name'], $c['charset'] ?? 'utf8mb4');
            self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => true,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
                PDO::ATTR_PERSISTENT         => (bool) ($c['persistent'] ?? false),
            ]);
            self::$pdo->exec("SET time_zone = '+00:00'");
            self::$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        }
        return self::$pdo;
    }

    /** Used by tests to drop the connection (e.g. simulate a crashed worker). */
    public static function disconnect(): void
    {
        self::$pdo = null;
        self::$depth = 0;
        self::$afterCommit = [];
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        $t0 = microtime(true);
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            if (is_int($value)) {
                $stmt->bindValue($name, $value, PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $stmt->bindValue($name, $value ? 1 : 0, PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($name, null, PDO::PARAM_NULL);
            } elseif (is_array($value)) {
                $stmt->bindValue($name, Json::encode($value), PDO::PARAM_STR);
            } else {
                $stmt->bindValue($name, (string) $value, PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        $ms = (microtime(true) - $t0) * 1000;
        if ($ms > (int) Config::get('app.slow_query_ms', 500)) {
            Logger::slowQuery($sql, $ms);
        }
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::query($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function column(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Returns affected row count (guarded transitions rely on this). */
    public static function exec(string $sql, array $params = []): int
    {
        return self::query($sql, $params)->rowCount();
    }

    public static function insert(string $table, array $data, bool $ignore = false): int
    {
        self::assertIdent($table);
        $cols = array_keys($data);
        foreach ($cols as $c) {
            self::assertIdent($c);
        }
        $sql = 'INSERT ' . ($ignore ? 'IGNORE ' : '') . 'INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')';
        $stmt = self::query($sql, $data);
        if ($ignore && $stmt->rowCount() === 0) {
            return 0;
        }
        return (int) self::pdo()->lastInsertId();
    }

    /** Builds "a=:a, b=:b" for UPDATE statements from trusted column names. */
    public static function setClause(array $data, string $paramPrefix = ''): string
    {
        $parts = [];
        foreach (array_keys($data) as $c) {
            self::assertIdent($c);
            $parts[] = $c . ' = :' . $paramPrefix . $c;
        }
        return implode(', ', $parts);
    }

    public static function prefixKeys(array $data, string $prefix): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[$prefix . $k] = $v;
        }
        return $out;
    }

    /** "(:p0,:p1,...)" plus params for IN lists. */
    public static function inList(array $values, string $prefix = 'in'): array
    {
        if (!$values) {
            return ['(NULL)', []];
        }
        $names = [];
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $names[] = ':' . $prefix . $i;
            $params[$prefix . $i] = $v;
        }
        return ['(' . implode(',', $names) . ')', $params];
    }

    public static function inTransaction(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Run $fn inside a transaction. Nested calls join the outer transaction.
     * The outermost call retries the whole closure on deadlock / lock timeout.
     */
    public static function transaction(callable $fn, int $retries = 3): mixed
    {
        if (self::$depth > 0) {
            self::$depth++;
            try {
                return $fn();
            } finally {
                self::$depth--;
            }
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            self::pdo()->beginTransaction();
            self::$depth = 1;
            self::$afterCommit = [];
            try {
                $result = $fn();
                self::pdo()->commit();
                self::$depth = 0;
                $hooks = self::$afterCommit;
                self::$afterCommit = [];
                foreach ($hooks as $hook) {
                    try {
                        $hook();
                    } catch (Throwable $e) {
                        Logger::error('after_commit_hook_failed', ['error' => $e->getMessage()]);
                    }
                }
                return $result;
            } catch (Throwable $e) {
                if (self::pdo()->inTransaction()) {
                    self::pdo()->rollBack();
                }
                self::$depth = 0;
                self::$afterCommit = [];
                if ($attempt < $retries && self::isRetryable($e)) {
                    usleep(random_int(20000, 120000) * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    /** Register work that must only happen once the current transaction has committed. */
    public static function afterCommit(callable $fn): void
    {
        if (self::$depth === 0) {
            $fn();
            return;
        }
        self::$afterCommit[] = $fn;
    }

    public static function isRetryable(Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $code = (int) ($e->errorInfo[1] ?? 0);
        return $code === 1213 || $code === 1205;
    }

    public static function isDuplicateKey(Throwable $e, ?string $keyName = null): bool
    {
        if (!$e instanceof PDOException || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
            return false;
        }
        return $keyName === null || str_contains((string) ($e->errorInfo[2] ?? ''), $keyName);
    }

    public static function isCheckViolation(Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [3819, 4025], true);
    }

    public static function isForeignKeyViolation(Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1451, 1452], true);
    }

    public static function now(): string
    {
        return Clock::now();
    }

    private static function assertIdent(string $name): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new LogicException('Unsafe SQL identifier: ' . $name);
        }
    }
}
