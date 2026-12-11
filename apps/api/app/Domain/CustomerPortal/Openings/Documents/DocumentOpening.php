<?php

namespace App\Domain\CustomerPortal\Openings\Documents;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Openings\PortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Document;

/**
 * Otevření dokladu v portálu (#278): předměty jsou vystavené doklady, které stránka odkazu ukazuje, zakázky i člověka
 * bez zakázky ({@see PortalDocuments::idsOf()}, #1915), a „otevřel“ je {@see DocumentOpened} v logu dokladu.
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

    public function shown(PortalLink $link): array
    {
        return PortalDocuments::idsOf($link);
    }

    public function record(ActionContext $context, string $subjectId): void
    {
        Document::query()->findOrFail($subjectId)->recorded($context, DocumentOpened::class);
    }
}
