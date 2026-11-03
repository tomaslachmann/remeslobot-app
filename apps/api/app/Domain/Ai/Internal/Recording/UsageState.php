<?php

namespace App\Domain\Ai\Internal\Recording;

/** Nakolik je spotřeba jednoho volání od poskytovatele úplná. */
enum UsageState: string
{
    case Unknown = 'unknown';
    case Partial = 'partial';
    case Complete = 'complete';
}
