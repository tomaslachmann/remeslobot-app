<?php

namespace App\Domain\Documents\Files\Subject;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Documents\Document;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Jobs\JobCustomer;

/**
 * Doklad jako vlastník souboru (#1452): PDF patří dokladu, ne zakázce, protože dobropis nemusí mít stejnou
 * zakázku jako faktura (rozhodnutí orchestrátora). Na časové ose je soubor u zakázky dokladu a jeho zákazník
 * je zákazník té zakázky.
 */
final class DocumentSubject implements FileSubject
{
    public const string NAME = 'document';

    public function name(): string
    {
        return self::NAME;
    }

    public function exists(string $id): bool
    {
        return AggregateLookup::exists(Document::class, $id);
    }

    public function jobId(string $id): string
    {
        return AggregateLookup::find(Document::class, $id)->job_id;
    }

    public function customerId(string $id): string
    {
        return JobCustomer::of($this->jobId($id));
    }
}
