<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount\Operations;

use App\Support\Registry\NamedRegistry;

/**
 * Registr operací nástroje `propose_bank_account` pod tagem {@see self::TAG}. Nástroj operaci jen najde podle jména.
 *
 * @extends NamedRegistry<BankAccountOperation>
 */
final class BankAccountOperations extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'assistant.bank_account_operations';

    protected function kind(): string
    {
        return 'Operace nad bankovním účtem';
    }

    protected function type(): string
    {
        return BankAccountOperation::class;
    }
}
