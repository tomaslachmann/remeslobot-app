<?php

namespace App\Domain\CustomerPortal\Openings\Quotes;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\Openings\PortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Otevření nabídky v portálu (#1538): předměty jsou odeslané nabídky zakázky odkazu ({@see SentQuotes::ofJob()}),
 * tedy ty, které stránka ukazuje; odkaz na člověka zakázku ani nabídky nemá. „Otevřel“ je {@see QuoteOpened} v logu
 * nabídky s poslední odeslanou verzí, kterou zákazník na stránce viděl.
 *
 * Verze se čte až při zápisu: odešle-li se verze 2 v milisekundovém okně mezi vykreslením stránky a zápisem, událost
 * řekne „viděl 2“, ačkoli stránka ukázala 1 (vědomě přijatá nepřesnost, předat verzi ze stránky by změnilo jádro).
 * Nabídku, kterou v tom okně smazal výmaz zákazníka (#1569), zápis přeskočí.
 */
final readonly class QuoteOpening implements PortalOpening
{
    public const string NAME = 'quote';

    public function name(): string
    {
        return self::NAME;
    }

    public function event(): string
    {
        return QuoteOpened::class;
    }

    public function shown(PortalLink $link): array
    {
        return $link->withJob(fn (string $jobId): array => SentQuotes::ofJob($jobId), fn (): array => []);
    }

    public function record(ActionContext $context, string $subjectId): void
    {
        $quote = Quote::query()->find($subjectId);
        $revision = SentQuotes::latest($subjectId);
        if ($quote !== null && $revision !== null) {
            $quote->recorded($context, $revision, QuoteOpened::class);
        }
    }
}
