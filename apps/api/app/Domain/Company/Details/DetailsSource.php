<?php

namespace App\Domain\Company\Details;

/** Odkud jsou potvrzené údaje firmy. */
enum DetailsSource: string
{
    /** Řemeslník ťuknutím potvrdil subjekt z registru (ARES). */
    case Register = 'register';
    /** Řemeslník údaje řekl sám: registr ho nenašel, je nová živnost, nebo registr neodpovídal. */
    case Manual = 'manual';
}
