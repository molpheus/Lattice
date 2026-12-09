<?php

declare(strict_types=1);

namespace Lattice\Effects;

use Lattice\Exception\EffectException;

final readonly class EffectExecutor
{
    /** @param array<class-string, \Closure> $handlers */
    public function __construct(private array $handlers = [], private ?TransactionManager $transaction = null)
    {
    }

    /** @param list<object> $effects */
    public function execute(array $effects): void
    {
        if ($effects === []) { return; }
        // Validate the entire batch before the first write or transaction starts.
        foreach ($effects as $effect) {
            if (!isset($this->handlers[$effect::class])) {
                throw new EffectException('No handler for Effect ' . $effect::class);
            }
        }
        $begun = false;
        try {
            if ($this->transaction !== null) {
                $this->transaction->begin();
                $begun = true;
            }
            foreach ($effects as $effect) {
                ($this->handlers[$effect::class])($effect);
            }
            if ($begun) {
                $this->transaction->commit();
                $begun = false;
            }
        } catch (\Throwable $error) {
            if ($begun) {
                try { $this->transaction->rollback(); } catch (\Throwable $rollback) {
                    throw new EffectException('Effect failed and rollback failed: ' . $rollback->getMessage(), 0, $error);
                }
            }
            throw new EffectException('Effect execution failed: ' . $error->getMessage(), 0, $error);
        }
    }
}
