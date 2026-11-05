<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome;

use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;

/** Kontrola připravená z YAML a případný požadavek na model, který při ní odpovídá. */
final readonly class PreparedOutcome
{
    /**
     * @param  Closure(TurnWorld): list<string>  $check
     * @param  (Closure(): void)|null  $preflight
     */
    public function __construct(private Closure $check, private ?Closure $preflight = null) {}

    public function assertSupported(): void
    {
        if ($this->preflight !== null) {
            ($this->preflight)();
        }
    }

    /** @return list<string> */
    public function run(TurnWorld $world): array
    {
        return ($this->check)($world);
    }
}
