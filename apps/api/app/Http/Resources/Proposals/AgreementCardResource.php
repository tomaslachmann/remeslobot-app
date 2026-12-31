<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\Types\Approval\Agreements\AgreementChoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Karta dohod po dosavadním výběru a odpovědích (#2538), stejná jako `agreements` u návrhu ve výpisu. `text` je věta celé
 * karty, `parts` jsou dohody v jejím pořadí (`says` co řekne, `details` co nahradí, ukončí a pro koho platí, `holds` už platí),
 * `notes` na co upozorní. `crossings` jsou střety, o kterých řemeslník rozhoduje: `question` je otázka, `between` patří zpátky
 * do odpovědi a do dalšího náhledu, `decision` je dosavadní odpověď (`act` = „Jednej sama“, `ask` = „Ptej se dál“, `null` = chybí).
 * Souhlas nese `parts`, `crossings` a `basis` právě téhle karty; potvrdit jde, až má odpověď každý střet.
 *
 * @phpstan-import-type View from AgreementChoice
 *
 * @property View $resource
 */
final class AgreementCardResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{text: string, parts: list<array{says: string, details: list<string>, holds: bool}>, notes: list<string>, crossings: list<array{between: list<string>, question: string, decision: 'act'|'ask'|null}>, basis: string} */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
