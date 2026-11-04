<?php

namespace App\Domain\Company;

/**
 * Stav firmy vůči předplatnému (`companies.mode`, datový model §2). Nová firma začíná ve
 * zkušebním období. Úsporný režim (CONTEXT: Úsporný režim) nastavuje jen jeho přepínač (#234).
 */
enum CompanyMode: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Reduced = 'reduced';
}
