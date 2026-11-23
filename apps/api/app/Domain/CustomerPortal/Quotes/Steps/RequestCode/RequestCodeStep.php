<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\RequestCode;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptanceCode;
use App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptStep;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Support\Tenancy\CompanyContext;

/**
 * „Přijímám“, první krok (#274 část E): pošle příjemci odkazu jednorázový kód k odeslané verzi, kterou stránka ukázala
 * ({@see AcceptanceCode::issue()}); stránka pak místo tlačítka ukáže pole kódu a přijetí ({@see AcceptStep}). Předmět
 * hledá stejně jako přijetí. Kód pošle jen k verzi, kterou jde přijmout, ať SMS nejde zbytečně: novější verze je
 * odmítnutí jako u přijetí, nabídka mimo čekání, po platnosti nebo bez pravdivé věty o dani taky.
 */
final readonly class RequestCodeStep implements PortalStep
{
    public function __construct(private AcceptanceCode $code) {}

    public function name(): string
    {
        return 'request_code';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        $quoteId = AcceptStep::sentQuoteOf($link, $input->subject);
        if ($quoteId === null || ! $this->code->offered($link)) {
            return null;
        }
        $refusal = self::awaiting($link, $quoteId, $input->subject) ?? $this->code->issue($link, $input->subject, $input->key);

        return $refusal === null ? new Result(Outcome::Ok, null) : StepRejection::of($refusal, 'Kód k přijetí nabídky neodešel.');
    }

    /** `null`, když verze čeká na přijetí jako u {@see AcceptQuote}; jinak kód odmítnutí. */
    private static function awaiting(PortalLink $link, string $quoteId, string $revisionId): ?string
    {
        return CompanyContext::run($link->company_id, function () use ($link, $quoteId, $revisionId): ?string {
            $latest = SentQuotes::latest($quoteId);
            if ($latest === null || strtolower($latest->id) !== strtolower($revisionId)) {
                return AcceptStep::CHANGED;
            }
            $today = Company::query()->findOrFail($link->company_id)->today();
            $sent = Quote::query()->whereKey($quoteId)->value('state') === Quote::SENT;

            return $sent && ! $latest->lapsedOn($today) && $latest->spokenPayable() !== null ? null : AcceptQuote::NOT_AWAITING;
        });
    }
}
