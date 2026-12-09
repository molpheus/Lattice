<?php

declare(strict_types=1);

namespace Lattice\Effects;

use Lattice\Exception\EffectException;

final class PdoTransactionManager implements TransactionManager
{
    private bool $active = false;

    public function __construct(private readonly \PDO $connection)
    {
    }

    public function begin(): void
    {
        if ($this->active || $this->connection->inTransaction()) {
            throw new EffectException('Refusing to join or roll back an existing transaction.');
        }
        if (!$this->connection->beginTransaction()) {
            throw new EffectException('Cannot begin PDO transaction.');
        }
        $this->active = true;
    }

    public function commit(): void
    {
        if (!$this->active || !$this->connection->commit()) {
            throw new EffectException('Cannot commit PDO transaction.');
        }
        $this->active = false;
    }

    public function rollback(): void
    {
        if (!$this->active) { throw new EffectException('No owned PDO transaction to roll back.'); }
        try {
            if (!$this->connection->inTransaction() || !$this->connection->rollBack()) {
                throw new EffectException('Cannot roll back PDO transaction.');
            }
        } finally {
            $this->active = false;
        }
    }
}
