<?php
declare(strict_types=1);

/**
 * Thin PDO wrapper. Every query goes through prepared statements.
 *
 *   $row  = Database::fetch('SELECT * FROM users WHERE id = ?', [$id]);
 *   $rows = Database::fetchAll('SELECT * FROM bookings WHERE status = :s', ['s' => 'confirmed']);
 *   $n    = Database::value('SELECT COUNT(*) FROM bookings');
 *   $id   = Database::insert('event_types', ['title' => 'Intro', ...]);
 *   Database::transaction(function (PDO $db) { ... });
 */
final class Database
{
    private static ?PDO $pdo = null;

    /** Lazily open one connection per request. */
    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $db = (array) config('db', []);
        self::$pdo = self::connect(
            (string) ($db['host'] ?? 'localhost'),
            (int) ($db['port'] ?? 3306),
            (string) ($db['name'] ?? ''),
            (string) ($db['user'] ?? ''),
            (string) ($db['pass'] ?? '')
        );

        return self::$pdo;
    }

    /**
     * Open a configured PDO connection (also used by install.php).
     * Session runs in UTC with strict SQL mode so bad data fails loudly.
     */
    public static function connect(string $host, int $port, string $name, string $user, string $pass): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);

        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // real server-side prepares
            PDO::ATTR_STRINGIFY_FETCHES  => false,
            PDO::ATTR_TIMEOUT            => 10,
        ]);

        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

        return $pdo;
    }

    /** Prepare + execute, returning the statement. */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $param = is_int($key) ? $key + 1 : (str_starts_with((string) $key, ':') ? (string) $key : ':' . $key);
            $type  = match (true) {
                is_int($value)  => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
            $stmt->bindValue($param, $value, $type);
        }
        $stmt->execute();

        return $stmt;
    }

    /** First row or null. */
    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** All rows. */
    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** First column of first row, or null. */
    public static function value(string $sql, array $params = []): mixed
    {
        $val = self::run($sql, $params)->fetchColumn();
        return $val === false ? null : $val;
    }

    /** Number of affected rows. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /**
     * INSERT a row; column names are whitelisted by regex (never user input).
     * Returns the new auto-increment ID.
     */
    public static function insert(string $table, array $data): int
    {
        self::assertIdentifier($table);
        $cols = array_keys($data);
        foreach ($cols as $c) {
            self::assertIdentifier((string) $c);
        }

        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $cols),
            implode(', ', array_map(static fn ($c) => ':' . $c, $cols))
        );
        self::run($sql, $data);

        return (int) self::pdo()->lastInsertId();
    }

    /**
     * UPDATE rows: Database::update('bookings', ['status' => 'cancelled'], 'id = :id', ['id' => 5]);
     * Data keys are prefixed internally so they never collide with WHERE params.
     */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        self::assertIdentifier($table);
        $sets   = [];
        $params = [];
        foreach ($data as $col => $val) {
            self::assertIdentifier((string) $col);
            $sets[]              = "`{$col}` = :set_{$col}";
            $params['set_' . $col] = $val;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $sets), $where);

        return self::execute($sql, $params + $whereParams);
    }

    /**
     * Run $fn inside a transaction; commits on success, rolls back on any
     * exception (then rethrows). Returns whatever $fn returns.
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** True when the exception is a duplicate-key / unique violation. */
    public static function isDuplicateKey(Throwable $e): bool
    {
        // 1062 = ER_DUP_ENTRY. SQLSTATE 23000 alone also covers FK/CHECK failures.
        return $e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    private static function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name)) {
            throw new InvalidArgumentException('Invalid SQL identifier.');
        }
    }
}
