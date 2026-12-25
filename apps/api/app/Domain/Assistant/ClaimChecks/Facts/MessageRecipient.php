<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\People\Person;
use App\Domain\Rooms\InboundRouting\InboundRoutes;

/**
 * Podklad kontroly {@see ClaimCheck::RECIPIENT}: komu text jde, jak člověka Bára zná z nástrojů (jméno a identifikátory),
 * s rolí zákazníka ({@see ClaimCheck::ROLE}), ať ho kontrola nesplete s řemeslníkem ze `speaks_for`. Slova řemeslníka
 * dokládají tvrzení jen pro toho, o kom mluvil: „Novákovi dej 5 %, Dvořákovi ne“ bez příjemce kontrola přiřkla tomu
 * druhému a správnou zprávu zastavila (živé přehrání PR #2361). Jeden tvar pro odpověď i zahajovanou zprávu.
 *
 * Když příjemce píše za zákazníky firmy (kontaktní osoba, {@see InboundRoutes::customersOf()}, #137), nese jejich jména
 * ({@see self::WRITES_FOR}, #2311): kdo ke komu patří, ví firma, a kontrola bez toho „napiš jeho ženě“ přiřkla jiné
 * zákaznici, o které byla řeč předtím.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class MessageRecipient
{
    /** Pole podkladu: jména zákazníků, za které příjemce firmě píše; chybí, když za nikoho. */
    public const string WRITES_FOR = 'writes_for';

    public function __construct(private InboundRoutes $routes) {}

    /**
     * Podklad o příjemci `$personId`; nic, když ho firma nemá (místnost bez člověka).
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(?string $personId): array
    {
        $person = $personId === null ? null : Person::query()->with('identifiers')->find($personId);
        if ($person === null) {
            return [];
        }
        // Seřazená: pořadí z databáze se mezi voláními může měnit a kontrola má dostat pokaždé stejný podklad.
        $customers = Person::query()->with('identifiers')->findMany($this->routes->customersOf($person->id))->map(fn (Person $customer): ?string => $customer->shownName())->filter()->sort()->values()->all();

        return [['kind' => ClaimCheck::RECIPIENT, 'content' => [ClaimCheck::ROLE => ClaimCheck::ROLE_CUSTOMER, 'name' => $person->display_name, 'identifiers' => $person->shownIdentifiers(), ...($customers === [] ? [] : [self::WRITES_FOR => $customers])]]];
    }
}
