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
 * „Přijímám“ u nabídky (#274 části C a E): předmětem je odeslaná verze, kterou stránka ukázala, takže přijetí se
 * váže na cenu, kterou zákazník viděl ({@see AcceptQuote}, ADR 0006). Verze se hledá jen u nabídek zakázky
 * odkazu, které odešly ({@see self::sentQuoteOf()}); jiná krok nenajde. Co smí, hlídá akce (jen strana z odkazu, `Job::involves`).
 *
 * Před akcí příjemce prokáže jednorázový kód ({@see AcceptanceCode}). Když ho odkaz nemá nabídnutý, krok není (404),
 * stejně jako krok, který stránka nenabízí; neprokázaný kód je odmítnutí s kódem pro text zákazníkovi (422). Kód
 * se spotřebuje až po provedeném přijetí, takže dvojí odeslání téhož formuláře s kódem jen přehraje výsledek.
 */
final readonly class AcceptStep implements PortalStep
{
    /** Mezitím odešla novější verze: zákazník ji má nejdřív vidět. */
    public const string CHANGED = 'quote_changed';

    public function __construct(private Actions $actions, private AcceptanceCode $code) {}

    public function name(): string
    {
        return 'accept';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        $quoteId = self::sentQuoteOf($link, $input->subject);
        if ($quoteId === null || ! $this->code->offered($link)) {
            return null;
        }
        $refusal = $this->code->proven($link, $input);
        if ($refusal !== null) {
            return StepRejection::of($refusal, 'Jednorázový kód k přijetí nabídky neplatí.');
        }
        // Verze agregátu se nehlídá: koncept nad odeslanou verzí přijetí nebrání, vazbu drží ID verze.
        $result = $this->actions->run($actor, new AcceptQuote($quoteId, $input->subject), $input->key);
        if ($result->ok()) {
            $this->code->used($link, $input);
        }

        return $result->outcome === Outcome::Conflict ? StepRejection::of(self::CHANGED, $result->reason ?? 'Nabídka má novější verzi.') : $result;
    }

    /** Nabídka zakázky odkazu, jejíž odeslaná verze je `$revisionId`; jinak `null` (koncept, cizí zakázka, není UUID). */
    public static function sentQuoteOf(PortalLink $link, string $revisionId): ?string
    {
        return CompanyContext::run($link->company_id, function () use ($link, $revisionId): ?string {
            $quoteId = QuoteRevision::query()->whereKey(Str::isUuid($revisionId) ? $revisionId : null)->whereNotNull('sent_at')->value('quote_id');

            return is_string($quoteId) && in_array($quoteId, SentQuotes::ofJob($link->job_id), true) ? $quoteId : null;
        });
    }
}
