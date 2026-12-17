<?php

namespace App\Domain\CustomerPortal\Quotes\Steps;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Verze nabídky, na kterou zákazník ze stránky odpovídá („Přijímám“ i „Odmítám“, #274, #1542): předmětem kroku je
 * odeslaná verze, kterou stránka ukázala, a hledá se jen u nabídek zakázky odkazu, které odešly; jiná krok nenajde.
 * Mezitím odeslaná novější verze je pro obě odpovědi tentýž text pro zákazníka.
 */
final class AnsweredRevision
{
    /** Mezitím odešla novější verze: zákazník ji má nejdřív vidět. */
    public const string CHANGED = 'quote_changed';

    /** Odeslaná verze `$revisionId` nabídky zakázky odkazu; jinak `null` (koncept, cizí zakázka, není UUID). */
    public static function of(PortalLink $link, string $revisionId): ?QuoteRevision
    {
        return CompanyContext::run($link->company_id, function () use ($link, $revisionId): ?QuoteRevision {
            $revision = QuoteRevision::query()->whereKey(Str::isUuid($revisionId) ? $revisionId : null)->whereNotNull('sent_at')->first();

            // Odkaz na člověka zakázku ani nabídky nemá, odpověď přes něj nejde (#1881).
            $sent = $link->withJob(fn (string $jobId): array => SentQuotes::ofJob($jobId), fn (): array => []);

            return $revision !== null && in_array($revision->quote_id, $sent, true) ? $revision : null;
        });
    }

    /** Konflikt verze z akce odpovědi jako odmítnutí kroku s textem pro zákazníka; jiný výsledek beze změny. */
    public static function conflictAsChanged(Result $result): Result
    {
        return $result->outcome === Outcome::Conflict ? StepRejection::of(self::CHANGED, $result->reason ?? 'Nabídka má novější verzi.') : $result;
    }
}
