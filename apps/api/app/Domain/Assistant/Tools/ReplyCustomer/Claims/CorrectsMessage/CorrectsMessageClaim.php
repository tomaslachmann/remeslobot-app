<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Tvrzení `corrects_message` (návrh §2.2 `corrects_message_id`, #633): odpověď opravuje dřívější
 * odchozí zprávu místnosti. Oporu dá jen odchozí zpráva místnosti zákazníka tahu
 * ({@see ScriptContent::$personId}); příchozí zpráva, zpráva jiné místnosti ani jiné firmy oporu
 * nedá a všechny dopadnou stejně, model se nedozví, jestli cizí zpráva existuje. Firma je vždy
 * z tahu (RLS), nikdy z tvrzení modelu.
 *
 * Oprava jde vždy ke schválení (#84, návrh §2.2): třída rizika jako u slevy z řemeslníkových slov
 * (`RelayedDiscountClaim`), takže odpověď s opravou jde na kartu, i když by jinak odešla sama, a krok
 * brány bere nejpřísnější rozhodnutí ze všech tvrzení odpovědi. `AlwaysConfirm` nejde, tah za
 * zákazníka by ji rovnou odmítl. Fráze nemá: omluvu a opravu řekne Bára vlastními slovy (#84).
 *
 * TODO(#58): povolení oblasti pro tenhle typ by opravu pustilo bez karty; oprava má jít vždy ke schválení (#84).
 * TODO(#84): historie místnosti v kontextu tahu ID zpráv nenese, model zatím nemá čím opravu označit;
 * omluvu a zobrazení opravy s odkazem na původní zprávu řeší #84.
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
            'message_id' => ['type' => 'string', 'description' => 'id odchozí zprávy v této místnosti, kterou opravuješ. Opravu napiš vlastními slovy, bez {claim:n}.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $id = $claim['message_id'] ?? null;
        $message = is_string($id) && Str::isUuid($id) && $script->personId !== null
            ? RoomMessage::query()->whereKey($id)->where('direction', MessageDirection::Outbound)->first()
            : null;

        return $message !== null && RoomCustomer::of($message->room_id) === $script->personId ? ['message_id' => $message->id] : null;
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
