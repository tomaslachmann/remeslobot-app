<?php

namespace App\Domain\Exports\Kinds;

use App\Domain\Exports\ExportsServiceProvider;
use App\Domain\Exports\Messages\PackLink;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů exportu (pod {@see ExportsServiceProvider::KINDS}).
 *
 * @extends NamedRegistry<ExportKind>
 */
final class ExportKinds extends NamedRegistry
{
    /** Druh, když volající jiný neřekne: všechna data firmy, „Odnes si všechno“ (#71). */
    public const string DEFAULT = 'company_data';

    /** Balík pro účetní za měsíc: jediný druh, který jde poslat odkazem e-mailem ({@see PackLink}, #1626). */
    public const string ACCOUNTANT = 'accountant_pack';

    protected function kind(): string
    {
        return 'Druh exportu';
    }

    protected function type(): string
    {
        return ExportKind::class;
    }
}
