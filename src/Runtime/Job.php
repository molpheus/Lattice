<?php
declare(strict_types=1);
namespace Lattice\Runtime;

final readonly class Job
{
    public string $id;
    public function __construct(public string $intent, public array $inputs = [], ?string $id = null)
    {
        $this->id = $id ?? bin2hex(random_bytes(16));
        if (!preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $this->id) || $intent === '' || strlen($intent) > 255 || preg_match('/[\x00-\x1f\x7f]/', $intent) || !array_is_list($inputs)) { throw new \InvalidArgumentException('Invalid Job identity or input list.'); }
        foreach ($inputs as $input) { if (!is_object($input)) { throw new \InvalidArgumentException('Job inputs must be Facts.'); } }
    }
}
