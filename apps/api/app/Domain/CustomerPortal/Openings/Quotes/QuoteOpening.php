<?php

namespace App\Domain\CustomerPortal\Openings\Quotes;

use App\Domain\Actions\ActionContext;
use App\Domain\CustomerPortal\Openings\PortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Otevření nabídky v portálu (#1538): předměty jsou odeslané nabídky zakázky odkazu ({@see SentQuotes::ofJob()}),
 * tedy ty, které stránka ukazuje; odkaz na člověka zakázku ani nabídky nemá. „Otevřel“ je {@see QuoteOpened} v logu
 * nabídky s poslední odeslanou verzí, kterou zákazník na stránce viděl.
 *
 * Verze se čte až při zápisu: odešle-li se verze 2 v milisekundovém okně mezi vykreslením stránky a zápisem, událost
 * řekne „viděl 2“, ačkoli stránka ukázala 1 (vědomě přijatá nepřesnost, předat verzi ze stránky by změnilo jádro).
 * `LogicException` (nabídka bez odeslané verze) nastat nemůže, `shown()` vrací jen odeslané nabídky.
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
        $revision = SentQuotes::latest($subjectId) ?? throw new LogicException("Nabídka {$subjectId} nemá odeslanou verzi, stránka ji neukazuje.");
        Quote::query()->findOrFail($subjectId)->recorded($context, $revision, QuoteOpened::class);
    }
}
