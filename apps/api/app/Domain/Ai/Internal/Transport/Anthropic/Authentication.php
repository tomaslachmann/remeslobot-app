<?php

namespace App\Domain\Ai\Internal\Transport\Anthropic;

/** Ověření transportu je vyměnitelné nezávisle na formátu zpráv. */
interface Authentication
{
    /** @return array<string, string> */
    public function headers(): array;
}
