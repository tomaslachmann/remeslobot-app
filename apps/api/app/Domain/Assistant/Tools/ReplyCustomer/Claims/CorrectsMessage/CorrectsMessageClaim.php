<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Tvrzení `corrects_message` (návrh §2.2 `corrects_message_id`, #633): odpověď opravuje dřívější
 * zprávu Báry. Oporu dá jen zpráva, kterou Bára psala zákazníkovi tahu ({@see ScriptContent::$personId})
 * a která odešla nebo možná odešla ({@see RoomMessage::mayHaveLeft()}); zakladatel 14. 11. 2026: „Jen odeslané
 * zprávy Báry (Recommended)“. Příchozí zpráva, zpráva řemeslníka, zpráva, která nikdy neodešla, zpráva
 * jiné místnosti ani jiné firmy oporu nedá a všechny dopadnou stejně, model se nedozví, jestli cizí zpráva
 * existuje. Firma je vždy z tahu (RLS), nikdy z tvrzení modelu.
 *
 * Oprava jde vždy ke schválení (#84, návrh §2.2), trvale: třída rizika jako u slevy z řemeslníkových slov
 * (`RelayedDiscountClaim`), takže odpověď s opravou jde na kartu, i když by jinak odešla sama, a krok brány
 * bere nejpřísnější rozhodnutí ze všech tvrzení odpovědi. `AlwaysConfirm` nejde, tah za zákazníka by ji
 * rovnou odmítl. Fráze nemá: omluvu a opravu řekne Bára vlastními slovy (#84).
 *
 * Pravidlo: povolení oblasti opravu bez karty nikdy nepustí, ani po samostatnosti (#58); tenhle typ
 * povolení dostat nesmí (manažer 14. 11. 2026 v #633: „Vždy schválení“ platí i po #58).
 * TODO(#84): historie místnosti v kontextu tahu ID zpráv nenese, model zatím nemá čím opravu označit;
 * omluvu a zobrazení opravy s odkazem na původní zprávu řeší #84. „Vždy schválení“ dnes drží jen u opravy
 * s tímhle tvrzením: oprava bez něj je pro bránu obyčejná odpověď a může odejít sama. #84 musí zajistit,
 * aby oprava bez tvrzení sama neodešla.
 */
final readonly class CorrectsMessageClaim implements ClaimKind, ConfirmUntilGranted
{
    public const string NAME = 'corrects_message';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME], 'description' => 'Odpověď opravuje dřívější zprávu, kterou zákazník od nás dostal. Oprava počká na souhlas řemeslníka.'],
            'message_id' => ['type' => 'string', 'description' => 'id tvé zprávy v této místnosti, která zákazníkovi odešla a kterou opravuješ. Opravu napiš vlastními slovy, bez {claim:n}.'],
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
