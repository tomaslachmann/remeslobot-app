<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Company;
use App\Domain\Company\Events\AssistantPairChosen;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Company\Persona\Pairs\AssistantPair;

/**
 * Výběr dvojice jméno a hlas parťáka (#1649): řemeslník ťukne na jednu ze čtyř hotových dvojic ({@see AssistantPair}),
 * což je přímá volba bez karty. Zapíše jméno, rod a klíč dvojice (`assistant_voice`); persona firmy je čte
 * od další zprávy ({@see CompanyAssistantPersonas}). Tvary jmen se neukládají: čtenář (#457) je vezme z {@see AssistantPair::forms()}
 * podle klíče. Beze změny je jen tatáž dvojice se shodným klíčem, jménem i rodem (po přejmenování větou, #1645, se zapíše znovu).
 * Zákazník nic nevybírá. Verzi nečeká: volba je poslední slovo řemeslníka a nic jiného na ní nestojí.
 */
final readonly class ChooseAssistantPair implements Action, ConcernsNoCustomer, CustomerNever, FreeForUser
{
    public const string UNKNOWN_PAIR = 'unknown_assistant_pair';

    public function __construct(public string $pair) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $pair = AssistantPair::fromKey($this->pair) ?? throw new Rejection(self::UNKNOWN_PAIR, 'Taková dvojice jméno a hlas není.');
        $company = LockedAggregate::find(Company::class, $context->companyId());
        if ([$company->getAttribute('assistant_voice'), $company->getAttribute('assistant_name'), $company->getAttribute('assistant_gender')] === [$pair->value, $pair->personaName(), $pair->gender()->value]) {
            return ['version' => $company->version, 'pair' => $pair->value, 'name' => $pair->personaName()];
        }
        AggregateVersion::advance($company, $company->version);
        $company->update([
            'assistant_name' => $pair->personaName(),
            'assistant_gender' => $pair->gender()->value,
            'assistant_voice' => $pair->value,
        ]);
        $context->record(AssistantPairChosen::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version, 'pair' => $pair->value, 'name' => $pair->personaName()];
    }
}
