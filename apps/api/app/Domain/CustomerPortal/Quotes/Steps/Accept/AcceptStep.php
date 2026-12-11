<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Accept;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * „Přijímám“ u nabídky (#274 část C): předmětem je odeslaná verze, kterou stránka ukázala, takže přijetí se
 * váže na cenu, kterou zákazník viděl ({@see AcceptQuote}, ADR 0006). Verze se hledá jen u nabídek zakázky
 * odkazu, které odešly ({@see self::sentRevisionOf()}); jiná krok nenajde. Co smí, hlídá akce (jen strana z odkazu, `Job::involves`).
 *
 * Přijetí je jeden krok bez jednorázového kódu (rozhodnutí zakladatele 4. 12. 2026, ADR 0005): stačí odkaz.
 * Dvojí odeslání téhož formuláře přehraje výsledek přes klíč idempotence formuláře jako u ostatních kroků.
 * Verzi, o jejíž dani nejde říct pravdivou větu, stránka k přijetí nenabízí a krok ji nepřijme ani z ručně
 * poslaného formuláře.
 */
final readonly class AcceptStep implements PortalStep
{
    /** Mezitím odešla novější verze: zákazník ji má nejdřív vidět. */
    public const string CHANGED = 'quote_changed';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'accept';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        $revision = self::sentRevisionOf($link, $input->subject);
        if ($revision === null) {
            return null;
        }
        if ($revision->spokenPayable() === null) {
            return StepRejection::of(AcceptQuote::NOT_AWAITING, 'O dani verze nejde říct pravdivou větu, přijetí se nenabízí.');
        }
        // Verze agregátu se nehlídá: koncept nad odeslanou verzí přijetí nebrání, vazbu drží ID verze.
        $result = $this->actions->run($actor, new AcceptQuote($revision->quote_id, $input->subject), $input->key);

        return $result->outcome === Outcome::Conflict ? StepRejection::of(self::CHANGED, $result->reason ?? 'Nabídka má novější verzi.') : $result;
    }

    /** Odeslaná verze `$revisionId` nabídky zakázky odkazu; jinak `null` (koncept, cizí zakázka, není UUID). */
    private static function sentRevisionOf(PortalLink $link, string $revisionId): ?QuoteRevision
    {
        return CompanyContext::run($link->company_id, function () use ($link, $revisionId): ?QuoteRevision {
            $revision = QuoteRevision::query()->whereKey(Str::isUuid($revisionId) ? $revisionId : null)->whereNotNull('sent_at')->first();

            // Odkaz na člověka zakázku ani nabídky nemá, přijetí přes něj nejde (#1881).
            $sent = $link->withJob(fn (string $jobId): array => SentQuotes::ofJob($jobId), fn (): array => []);

            return $revision !== null && in_array($revision->quote_id, $sent, true) ? $revision : null;
        });
    }
}
