<?php

namespace App\Domain\Assistant\Subjects\Job;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;

/**
 * Otevřený doklad zakázky je vystavený doklad se stavem úhrady „k úhradě“ nebo „po splatnosti“ (doporučení
 * z review #662, použité v #52); koncept otevřený není. Definici drží {@see DocumentBilling::hasOpen()},
 * ať ji část dokladů ve složce (`OpenItems`) nepíše podruhé.
 *
 * TODO(#502): u zrušené zakázky je otevřená i uhrazená zálohová faktura, dokud k ní nevznikne dobropis (#54;
 * CONTEXT: Zrušeno); zálohová faktura jako typ dokladu dnes není.
 */
final readonly class UnpaidJobDocuments implements OpenJobDocuments
{
    public function existFor(string $jobId): bool
    {
        return DocumentBilling::hasOpen($jobId, Company::current()->today());
    }
}
