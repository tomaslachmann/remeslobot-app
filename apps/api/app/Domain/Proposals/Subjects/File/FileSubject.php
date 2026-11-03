<?php

namespace App\Domain\Proposals\Subjects\File;

use App\Domain\Files\Files;
use App\Domain\Proposals\Subjects\ProposalSubject;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Návrh k souboru: upozornění, že soubor neprošel kontrolou virů (#160). */
final readonly class FileSubject implements ProposalSubject
{
    public const string NAME = 'file';

    public function __construct(private Files $files) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        if (! $this->files->exists($id)) {
            throw new ModelNotFoundException('Soubor nebyl nalezen.');
        }
    }
}
