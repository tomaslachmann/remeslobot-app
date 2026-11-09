<?php

namespace App\Domain\Proposals\Subjects\File;

use App\Domain\Events\CueSubject;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\StoredFiles;
use App\Domain\Proposals\Subjects\ProposalSubject;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Návrh k souboru: upozornění, že soubor neprošel kontrolou virů (#160). */
final readonly class FileSubject implements ProposalSubject
{
    public const string NAME = 'file';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        if (! StoredFiles::exists($id)) {
            throw new ModelNotFoundException('Soubor nebyl nalezen.');
        }
    }

    public function customerId(string $id): ?string
    {
        return FileCustomer::ofFile($id);
    }

    /** Upozornění na soubor je technické, k zákazníkovi od něj nevede cesta. */
    public function roomIds(array $ids): array
    {
        return [];
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    /** Soubory jsou technické přechody (tabulka testů #522), podnět nemají. */
    public function cueSubject(string $id): ?CueSubject
    {
        return null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }
}
