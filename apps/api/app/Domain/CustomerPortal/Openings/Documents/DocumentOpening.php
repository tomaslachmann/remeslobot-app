<?php

namespace App\Domain\CustomerPortal\Openings\Documents;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Openings\PortalOpening;
use App\Domain\Documents\Document;

/**
 * Otevření dokladu v portálu (#278): předměty jsou vystavené doklady zakázky, které stránka ukazuje
 * ({@see PortalDocuments::idsOfJob()}), a „otevřel“ je {@see DocumentOpened} v logu dokladu.
 */
final readonly class DocumentOpening implements PortalOpening
{
    public const string NAME = 'document';

    public function name(): string
    {
        return self::NAME;
    }

    public function event(): string
    {
        return DocumentOpened::class;
    }

    public function shown(string $jobId): array
    {
        return PortalDocuments::idsOfJob($jobId);
    }

    public function record(ActionContext $context, string $subjectId): void
    {
        Document::query()->findOrFail($subjectId)->recorded($context, DocumentOpened::class);
    }
}
