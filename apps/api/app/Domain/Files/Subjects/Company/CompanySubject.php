<?php

namespace App\Domain\Files\Subjects\Company;

use App\Domain\Files\Subjects\FileSubject;
use App\Support\Tenancy\CompanyContext;

final class CompanySubject implements FileSubject
{
    public function name(): string
    {
        return 'company';
    }

    public function exists(string $id): bool
    {
        return strtolower($id) === CompanyContext::active();
    }

    public function jobId(string $id): ?string
    {
        return null;
    }

    public function idsOfJob(string $jobId): null
    {
        return null;
    }

    public function customerId(string $id): ?string
    {
        return null;
    }
}
