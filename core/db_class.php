<?php
/**
 * Database base class: connection only. Every Model class extends this.
 * PostgreSQL (Supabase when hosted) through PDO.
 */
require_once __DIR__ . '/db_cred.php';

class Database
{
    protected PDO $conn;
    private static ?PDO $shared = null;   // one connection per request

    /** Open a connection (with SSL for Supabase). */
    public static function open(): PDO
    {
        $dsn = 'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';connect_timeout=10';
        if (DB_SSL) {
            if (DB_SSL_CA !== '') {
                // The certificate comes in as text (an environment variable); PostgreSQL needs it as a file
                $caFile = sys_get_temp_dir() . '/packe-db-ca-' . md5(DB_SSL_CA) . '.pem';
                if (!is_file($caFile)) {
                    file_put_contents($caFile, str_replace('\n', "\n", DB_SSL_CA));
                }
                $dsn .= ';sslmode=verify-full;sslrootcert=' . $caFile;
            } else {
                // Without the CA the link is still encrypted, but the server is not verified
                $dsn .= ';sslmode=require';
            }
        }
        // PHP 8.4 moved this option to its own class; the live site runs PHP 8.3
        $oneTrip = PHP_VERSION_ID >= 80400 ? \Pdo\Pgsql::ATTR_DISABLE_PREPARES : PDO::PGSQL_ATTR_DISABLE_PREPARES;
        return new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE                 => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE      => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES        => false,
            // Send the SQL and its values together: still bound separately (no SQL injection), in one trip
            // instead of two, and it works with Supabase's connection pooler
            $oneTrip                          => true,
        ]);
    }

    public function __construct()
    {
        if (self::$shared === null) {
            try {
                self::$shared = self::open();
            } catch (PDOException $e) {
                error_log('DB connection failed: ' . $e->getMessage());
                http_response_code(500);
                die('We could not connect to the database. Please try again shortly.');
            }
        }
        $this->conn = self::$shared;
    }

    /** Bind the values by type (i = whole number, d = decimal, s = text; null stays NULL) and run the query. */
    private function run(string $sql, string $types, array $params): PDOStatement
    {
        if (strlen($types) !== count($params)) {
            throw new ArgumentCountError('The number of types and values must match.');
        }
        $stmt = $this->conn->prepare($sql);
        foreach (array_values($params) as $i => $value) {
            if ($value === null) {
                $stmt->bindValue($i + 1, null, PDO::PARAM_NULL);
            } elseif ($types[$i] === 'i') {
                $stmt->bindValue($i + 1, (int) $value, PDO::PARAM_INT);
            } elseif ($types[$i] === 'd') {
                $stmt->bindValue($i + 1, (string) (float) $value, PDO::PARAM_STR);
            } else {
                $stmt->bindValue($i + 1, (string) $value, PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        return $stmt;
    }

    /** Run a SELECT and return all rows (empty array if none). */
    protected function fetchAll(string $sql, string $types = '', array $params = []): array
    {
        return $this->run($sql, $types, $params)->fetchAll();
    }

    /** Run a SELECT and return one row or null. */
    protected function fetchOne(string $sql, string $types = '', array $params = []): ?array
    {
        $rows = $this->fetchAll($sql, $types, $params);
        return $rows[0] ?? null;
    }

    /** Run an INSERT/UPDATE/DELETE and return the number of affected rows. */
    protected function execute(string $sql, string $types = '', array $params = []): int
    {
        return $this->run($sql, $types, $params)->rowCount();
    }

    /** Run an INSERT and return the new row's id ($idColumn is always a fixed name from our own code). */
    protected function insert(string $idColumn, string $sql, string $types = '', array $params = []): int
    {
        return (int) $this->run($sql . ' RETURNING ' . $idColumn, $types, $params)->fetchColumn();
    }

    protected function beginTransaction(): void
    {
        $this->conn->beginTransaction();
    }

    protected function commitTransaction(): void
    {
        $this->conn->commit();
    }

    protected function rollbackTransaction(): void
    {
        if ($this->conn->inTransaction()) {
            $this->conn->rollBack();
        }
    }
}
