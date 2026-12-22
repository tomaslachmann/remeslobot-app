<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\PersonRoom;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\Unassignment\ReturnedMessages;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\SignIn\SignInRejected;
use App\Http\Controllers\Exports\ExportController;
use App\Http\OpenApi\Names\RegistryNames;

/**
 * Kódy odmítnutí, podle kterých aplikace jedná (#1979): kontrakt je vypíše ve výčtu
 * `RejectionCode` a mobil s nimi porovnává jen přes ten typ, takže překlep nebo přejmenování
 * shodí kontrolu typů. Každý kód má jednu definici u toho, kdo odmítá; tady se jen vyjmenují.
 * Kód, na který má aplikace nově reagovat, se přidá sem; dokud tu není, mobil ho přes `isCode`
 * neporovná. Odebrání kódu shodí kontrolu typů mobilu všude, kde ho používá, a to je záměr.
 * Že je kód jen jednou a v `app/` jen ve své konstantě, hlídá `tests/Arch/RejectionCodesTest`.
 * Ostatní kódy server posílá dál a aplikace u nich ukáže `message`.
 */
final class RejectionCodeName implements RegistryNames
{
    public static function names(): array
    {
        return [
            SignInRejected::CONSENTS_REQUIRED,
            SignInRejected::CONSENTS_OUTDATED,
            SignInRejected::DEVICE_TAKEN,
            SignInRejected::INVALID_EMAIL,
            SignInRejected::EMAIL_UNVERIFIED,
            RegisterSigningKey::KEY_EXISTS,
            AssignRoom::ALREADY_ASSIGNED,
            ReturnedMessages::NOT_ASSIGNED,
            RefuseOutbound::UNREACHABLE_CHANNEL,
            PersonRoom::NO_CONTACT,
            PersonRoom::UNREACHABLE,
            UndoMessage::NOT_QUEUED,
            UndoMessage::ALREADY_DISPATCHED,
            ExportController::EXPIRED,
        ];
    }
}
