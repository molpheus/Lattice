<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\DefinitionException;

final class Intent
{
    /** @var list<string> */
    private array $inputs = [];
    private ?string $output = null;
    /** @var list<class-string> */
    private array $requirements = [];

    /** @internal Obtain definitions through Application::intent(). */
    public function __construct(
        public readonly string $name,
        private readonly \Closure $onChange,
    ) {
    }

    public function input(string ...$types): self
    {
        $inputs = $this->inputs;
        foreach ($types as $type) {
            $type = Type::canonical($type);
            if (in_array($type, $inputs, true)) {
                throw new DefinitionException("Intent {$this->name} declares duplicate input {$type}.");
            }
            $inputs[] = $type;
        }

        $this->inputs = $inputs;
        ($this->onChange)();
        return $this;
    }

    public function result(string $type): self
    {
        $this->output = Type::canonical($type);
        ($this->onChange)();
        return $this;
    }

    public function require(string ...$constraints): self
    {
        $this->requirements = MethodSignature::requirements([...$this->requirements, ...$constraints]);
        ($this->onChange)();
        return $this;
    }

    /** @return list<class-string> */
    public function requirements(): array
    {
        return $this->requirements;
    }

    /** @return list<string> */
    public function inputs(): array
    {
        return $this->inputs;
    }

    public function output(): string
    {
        return $this->output ?? throw new DefinitionException("Intent {$this->name} has no result type.");
    }
}
