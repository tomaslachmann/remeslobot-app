<?php

namespace App\Domain\Rooms\Outbound\FirstContact;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\RoomMessage;
use App\Models\User;

/**
 * Oznámení AI pro zprávu parťáka (ADR 0033), které člověku, který Báře nikdy nepsal, řekne i firmu (#1591, zakladatel
 * 25. 11. 2026: „jen na pokyn nebo po souhlasu řemeslníka na kartě, se jménem řemeslníka a firmy ve zprávě“): dostane
 * zprávu z čísla, které nezná, tak z ní musí poznat, kdo píše. Volá ho převzetí odchozí zprávy ({@see ClaimMessage})
 * tam, kde zpráva oznámení AI nese, takže platí pro každou cestu zprávy parťáka (karta, šablona, Hlídač, portál) a podle
 * původu ani kanálu se nevětví. Zprávu, kterou píše řemeslník sám nebo jeho jménem, nemění: odejde přesně, jak ji viděl.
 *
 * „Nikdy nepsal“ = místnost nemá žádnou příchozí zprávu, kterýmkoli kanálem. Kdy oznámení zpráva nese (jednou v kanálu,
 * po neodeslané znovu), rozhoduje {@see AiDisclosure::opens()}. Firma se vynechá, když se jmenuje přesně jako
 * zastupovaný člen (OSVČ z ARES: „Jan Hájek“), a zastupovaného známe jménem; porovnání řetězců, nic se neskloňuje.
 * Čte ve firmě převzetí.
 */
final readonly class FirstContact
{
    public function __construct(private CustomerPersonas $personas) {}

    /** Oznámení AI, kterým zpráva `$message` začne; člověku, který nikdy nepsal, i s firmou. */
    public function disclosure(RoomMessage $message): string
    {
        $persona = $this->personas->of($message->company_id);

        return AiDisclosure::text($persona, $this->neverWrote($message->room_id) ? $this->company($persona) : null);
    }

    private function neverWrote(string $roomId): bool
    {
        return ! RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Inbound)->exists();
    }

    /** Firma, za kterou parťák píše; `null`, když by jen opakovala jméno zastupovaného („pana Hájka z firmy Jan Hájek“). */
    private function company(AssistantPersona $persona): ?string
    {
        $company = trim(Company::current()->name);
        $memberId = Principal::memberId(Company::current()->id);
        $name = $memberId === null ? null : User::query()->whereKey($memberId)->value('name');

        return $persona->principal()->data() !== null && is_string($name) && trim($name) === $company ? null : $company;
    }
}
