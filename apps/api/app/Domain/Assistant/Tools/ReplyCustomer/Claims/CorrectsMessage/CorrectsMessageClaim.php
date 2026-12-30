<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage;

use App\Domain\Actions\Risk\AlwaysPropose\AlwaysPropose;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Tvrzení `corrects_message` (návrh §2.2 `corrects_message_id`, #633): odpověď opravuje dřívější
 * zprávu Báry. Oporu dá jen zpráva, kterou Bára psala zákazníkovi tahu ({@see ScriptContent::$personId})
 * a která odešla nebo možná odešla ({@see RoomMessage::mayHaveLeft()}); zakladatel 14. 11. 2026: „Jen odeslané
 * zprávy Báry (Recommended)“. Zákazník tahu má jedinou místnost (`rooms` je unikátní podle firmy a člověka,
 * přiřazení i sloučení zprávy do ní přesunou a přesměrovaná místnost se na ni přeloží, `MoveMessages`), takže
 * porovnání zákazníka zprávy se zákazníkem tahu je porovnání místnosti. Příchozí zpráva, zpráva řemeslníka,
 * zpráva, která nikdy neodešla, zpráva místnosti jiného člověka (i místnosti bez člověka) ani jiné firmy oporu
 * nedá a všechny dopadnou stejně, model se nedozví, jestli cizí zpráva existuje. Firma je vždy z tahu (RLS),
 * nikdy z tvrzení modelu.
 *
 * Oprava jde vždy ke schválení (#84, návrh §2.2), trvale: třída rizika `AlwaysPropose` jako u slevy z řemeslníkových
 * slov (`RelayedDiscountClaim`, #1612), takže odpověď s opravou jde na kartu, i když by jinak odešla sama, a krok brány
 * bere nejpřísnější rozhodnutí ze všech tvrzení odpovědi. `AlwaysConfirm` nejde, tah za zákazníka by ji
 * rovnou odmítl. Fráze nemá: omluvu a opravu řekne Bára vlastními slovy (#84).
 *
 * Pravidlo: povolení oblasti opravu bez karty nikdy nepustí, ani s dohodou o samostatnosti (manažer 14. 11. 2026
 * v #633: „Vždy schválení“ platí i po #58); třída rizika se na povolení vůbec neptá.
 *
 * Kdy se Bára spletla, pozná model, ne kód (#84, ADR 0041): id opravované zprávy vidí v historii místnosti
 * (`RoomTurnSubject::describe`), a opravu, která tvrzení nemá, najde kontrolní volání (`CustomerReplyCheck`) i bez
 * omluvy podle toho, co Bára zákazníkovi dřív poslala (`assistant_said`): model dostane nález a další pokus, takže
 * oprava bez tvrzení sama neodejde. Popis tvrzení i nález mu řeknou, ať opravu pošle s tvrzením a nevynechá ji. Původní zpráva se nemění
 * ani nemaže; oprava je nová zpráva a odkaz na původní nese ve svých tvrzeních (`room_messages.claims`).
 */
final readonly class CorrectsMessageClaim implements AlwaysPropose, SingleIdClaim
{
    public const string NAME = 'corrects_message';

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'message_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME], 'description' => 'Odpověď mění, popírá nebo jako chybný přiznává poslední údaj či slib, který od tebe zákazník k té věci dostal. Termín jiné zakázky nebo další návštěvy oprava není. Omluv se a řekni, co platí. Oprava počká na souhlas řemeslníka. Když kontrola najde opravu bez tohoto tvrzení, pošli ji znovu s ním: opravu nevynechávej a opravený údaj bez něj neposílej. Když id zprávy nemáš, zeptej se řemeslníka.'],
            $this->idKey() => ['type' => 'string', 'description' => 'id tvé zprávy z historie této místnosti, která zákazníkovi odešla a kterou opravuješ. Opravu napiš vlastními slovy, bez {claim:n}; opravený údaj (cena, termín) potřebuje vlastní tvrzení jako jinde.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $id = $claim['message_id'] ?? null;
        $message = is_string($id) && Str::isUuid($id) && $script->personId !== null
            ? RoomMessage::query()->whereKey($id)->where('direction', MessageDirection::Outbound)->where('author_kind', AuthorKind::Assistant)->first()
            : null;

        return $message !== null && $message->mayHaveLeft() && RoomCustomer::of($message->room_id) === $script->personId
            ? ['message_id' => $message->id]
            : null;
    }

    /** Fráze nemá: opravu Bára řekne vlastními slovy, tvrzení je jen odkaz a důvod ke kartě. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Zpráva mimo místnost je omyl modelu: dostane chybu a další pokus, nic neodešlo. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }
}
