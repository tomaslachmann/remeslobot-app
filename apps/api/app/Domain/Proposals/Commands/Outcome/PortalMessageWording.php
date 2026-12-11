<?php

namespace App\Domain\Proposals\Commands\Outcome;

/**
 * Slova věty souhlasu o zprávě s dokladem ({@see PortalMessageNote}) v rodu svého dokladu: faktura „na ni … neodešla“,
 * dobropis „na něj … neodešel“. Každý příkaz, který doklad vystaví a pošle, má vlastní slova; kdy která platí,
 * rozhoduje jen {@see PortalMessageNote}.
 */
final readonly class PortalMessageWording
{
    /**
     * @param  string  $sent  zpráva je zařazená: `%s` je slovo kanálu
     * @param  string  $held  zpráva čeká na ráno: `%s` slovo kanálu, `%s` kdy odejde
     * @param  array<string, string>  $unsent  proč zpráva neodešla, podle kódu `PortalMessageOutcome`
     * @param  string  $failed  neodešla z jiného důvodu, než má `$unsent`
     */
    public function __construct(public string $sent, public string $held, public array $unsent, public string $failed) {}
}
