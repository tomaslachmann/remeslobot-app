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
 * odkazu, které odešly; jiná krok nenajde. Co smí, hlídá akce (jen strana z odkazu, `Job::involves`).
 *
 * Jednorázový kód ({@see AcceptanceCode}) se čte až při běhu kroku, ne v konstruktoru: registr kroků je singleton
 * a vazbu kódu dosazuje část E (a testy). Když ho odkaz nemá nabídnutý, krok není (404), stejně jako krok, který
 * stránka nenabízí; neprokázaný kód je odmítnutí s kódem pro text zákazníkovi (422).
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
        $quoteId = CompanyContext::run($link->company_id, function () use ($link, $input): ?string {
            $quoteId = QuoteRevision::query()->whereKey(Str::isUuid($input->subject) ? $input->subject : null)->whereNotNull('sent_at')->value('quote_id');

            return is_string($quoteId) && in_array($quoteId, SentQuotes::ofJob($link->job_id), true) ? $quoteId : null;
        });
        /** @var AcceptanceCode $code rozhraní, ne dnešní vazba: provedení dosadí část E */
        $code = app(AcceptanceCode::class);
        if ($quoteId === null || ! $code->offered($link)) {
            return null;
        }
        $refusal = $code->proven($link, $input);
        if ($refusal !== null) {
            return StepRejection::of($refusal, 'Jednorázový kód k přijetí nabídky neplatí.');
        }
        // Verze agregátu se nehlídá: koncept nad odeslanou verzí přijetí nebrání, vazbu drží ID verze.
        $result = $this->actions->run($actor, new AcceptQuote($quoteId, $input->subject), $input->key);

        return $result->outcome === Outcome::Conflict ? StepRejection::of(self::CHANGED, $result->reason ?? 'Nabídka má novější verzi.') : $result;
    }
}
