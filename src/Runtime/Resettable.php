<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** A long-lived worker calls this after every job, including failed jobs. */
interface Resettable { public function reset(): void; }
