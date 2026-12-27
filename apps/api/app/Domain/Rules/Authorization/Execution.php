<?php

namespace App\Domain\Rules\Authorization;

/** Smí se úkon provést ({@see Decision}, ADR 0051)? Pořadí případů je od nejvolnějšího po nejpřísnější. */
enum Execution: int
{
    case Allow = 0;

    /** Úkon chce souhlas řemeslníka: tak je to i bez dohody. */
    case RequireApproval = 1;

    case Deny = 2;

    public function stricterThan(self $other): bool
    {
        return $this->value > $other->value;
    }
}
