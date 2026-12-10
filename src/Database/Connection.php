<?php

declare(strict_types=1);

namespace Lattice\Database;

use Lattice\Effects\PdoTransactionManager;
use Lattice\Effects\TransactionManager;
use Lattice\Exception\DatabaseException;
use Lattice\Exception\EffectException;

/** One lazily opened PDO connection per explicitly registered resource instance. */
final class Connection implements TransactionManager, \Lattice\Runtime\Resettable
{
    private ?\PDO $connection = null;
    private ?PdoTransactionManager $manager = null;
    private array $options;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        array $options = [],
    ) {
        if (!class_exists(\PDO::class)) { throw new DatabaseException('The PDO extension is required.'); }
        if ($dsn === '' || str_contains($dsn, "\0")) { throw new \InvalidArgumentException('A non-empty database DSN without NUL bytes is required.'); }
        $this->options = $options + [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC];
        // Query failures must be exceptions so Effect batches can roll back.
        $this->options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_EXCEPTION;
    }

    public function pdo(): \PDO
    {
        if ($this->connection === null) {
            try { $this->connection = new \PDO($this->dsn, $this->username, $this->password, $this->options); } catch (\PDOException $error) {
                throw new DatabaseException('Database connection failed.', 0, $error);
            }
        }
        return $this->connection;
    }

    public function query(string $sql, array $parameters = []): \PDOStatement
    {
        try {
            $statement = $this->pdo()->prepare($sql);
            if ($statement === false || !$statement->execute($parameters)) { throw new DatabaseException('Database statement failed.'); }
            return $statement;
        } catch (\PDOException $error) {
            throw new DatabaseException('Database query failed.', 0, $error);
        }
    }

    public function execute(string $sql, array $parameters = []): int
    {
        $statement = $this->query($sql, $parameters);
        try { return $statement->rowCount(); } finally { $statement->closeCursor(); }
    }

    public function begin(): void
    {
        $this->manager ??= new PdoTransactionManager($this->pdo());
        $this->manager->begin();
    }

    public function commit(): void
    {
        if ($this->manager === null) { throw new EffectException('No database transaction was started.'); }
        $this->manager->commit();
    }

    public function rollback(): void
    {
        if ($this->manager === null) { throw new EffectException('No database transaction was started.'); }
        $this->manager->rollback();
    }

    /** Explicit worker boundary: discard any unfinished transaction and reopen lazily. */
    public function reset(): void
    {
        try {
            if ($this->connection !== null && $this->connection->inTransaction()) { $this->connection->rollBack(); }
        } finally { $this->manager = null; $this->connection = null; }
    }
}
