<?php

namespace App\Domain\Files\Subjects\Person;

use App\Domain\Files\Subjects\FileSubject;
use App\Domain\People\PersonCustomer;
use App\Domain\People\PersonLookup;

final readonly class PersonSubject implements FileSubject
{
    public function __construct(private PersonLookup $people) {}

    public function name(): string
    {
        return 'person';
    }

    public function exists(string $id): bool
    {
        return $this->people->exists($id);
    }

    public function jobId(string $id): ?string
    {
        return null;
    }

    public function customerId(string $id): string
    {
        return PersonCustomer::of($id);
    }
}
