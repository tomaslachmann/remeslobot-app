<?php

namespace App\Domain\Assistant\Tools\UpdateJobContact\Operations;

use App\Support\Registry\NamedRegistry;

/**
 * Registr operací nástroje `update_job_contact` pod tagem {@see self::TAG}. Nástroj operaci jen najde podle jména.
 *
 * @extends NamedRegistry<JobContactOperation>
 */
final class JobContactOperations extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'assistant.job_contact_operations';

    protected function kind(): string
    {
        return 'Operace nad kontaktní osobou zakázky';
    }

    protected function type(): string
    {
        return JobContactOperation::class;
    }
}
