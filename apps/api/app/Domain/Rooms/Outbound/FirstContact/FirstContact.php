<?php

namespace App\Domain\Rooms\Outbound\FirstContact;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kdo píše člověku, který nikdy nepsal (#1591, zakladatel 25. 11. 2026: „jen na pokyn nebo po souhlasu řemeslníka na
 * kartě, se jménem řemeslníka a firmy ve zprávě“): dostane zprávu z čísla, které nezná, tak z ní musí poznat, kdo píše.
 *
 * Zpráva parťáka to řekne v oznámení AI ({@see self::disclosure()}). Volá ho převzetí odchozí zprávy ({@see ClaimMessage})
 * tam, kde zpráva oznámení AI nese, takže platí pro každou cestu zprávy parťáka (karta, šablona, Hlídač, portál) a podle
 * původu ani kanálu se nevětví. „Nikdy nepsal“ = místnost nemá žádnou příchozí zprávu, kterýmkoli kanálem. Kdy oznámení
 * zpráva nese (jednou v kanálu, po neodeslané znovu), rozhoduje {@see AiDisclosure::opens()}.
 *
 * Zpráva řemeslníka to řekne podpisem „Jan Hájek, Hájek podlahy“ na konci ({@see self::signOff()}), který řemeslník vidí
 * dřív, než ji schválí nebo odešle (zakladatel 13. 12. 2026: „Podpis viditelný na kartě (Doporučeno)“): karta ho má v textu
 * od vzniku ({@see self::signed()}) a „Píšu sám“ ho dostane v místnosti k zobrazení. Při odeslání se nepřidává nic, odejde
 * přesně to, co viděl. Podpis nese jen první zpráva: místnost nemá příchozí zprávu ani odchozí, která k člověku došla nebo
 * ještě dojít může.
 *
 * Firma se vynechá, když se jmenuje přesně jako člověk, za kterého zpráva mluví (OSVČ z ARES: „Jan Hájek“); porovnání
 * řetězců, nic se neskloňuje. Čte ve firmě z kontextu.
 */
final readonly class FirstContact
{
    /** Odstavec mezi textem zprávy a podpisem. */
    public const string SIGN_OFF_SEPARATOR = "\n\n";

    public function __construct(private CustomerPersonas $personas) {}

    /** Oznámení AI, kterým zpráva `$message` začne; člověku, který nikdy nepsal, i s firmou. */
    public function disclosure(RoomMessage $message): string
    {
        return $this->opening($message->company_id, $message->room_id);
    }

    /**
     * Text odchozí zprávy `$message` bez oznámení AI, které jí přidalo převzetí ({@see ClaimMessage}): text, se kterým se
     * zařadila. Oznámení je text z kódu ({@see AiDisclosure::text()}), s firmou i bez ní, podle toho, jestli člověk tehdy
     * psal; porovnává se celý řetězec, nic se nečte z jazyka. Když se persona od převzetí změnila, vrátí celé tělo.
     */
    public function withoutDisclosure(RoomMessage $message): string
    {
        if (! $message->ai_disclosure) {
            return $message->body;
        }
        $persona = $this->personas->of($message->company_id);
        foreach ([AiDisclosure::text($persona, $this->principalCompany($persona)), AiDisclosure::text($persona)] as $opening) {
            if (str_starts_with($message->body, "{$opening} ")) {
                return substr($message->body, strlen($opening) + 1);
            }
        }

        return $message->body;
    }

    /**
     * Oznámení AI, kterým začne zpráva parťáka firmy `$companyId` do místnosti `$roomId` (i věta pro model, #2033).
     * Bez místnosti (`null`: člověk ji ještě nemá, vznikne až se zprávou, #1936) nikdy nepsal, takže i s firmou.
     */
    public function opening(string $companyId, ?string $roomId): string
    {
        $persona = $this->personas->of($companyId);
        $wrote = $roomId !== null && $this->messages($roomId)->where('direction', MessageDirection::Inbound)->exists();

        return AiDisclosure::text($persona, $wrote ? null : $this->principalCompany($persona));
    }

    /**
     * Podpis zprávy, kterou člen `$userId` píše do místnosti `$roomId` jako první: „jméno, firma“, u účtu bez jména jen
     * firma. `null`, když místnost už nějakou zprávu má (zpráva není první).
     */
    public function signOff(string $roomId, ?string $userId): ?string
    {
        if ($this->messages($roomId)->where(fn (Builder $q) => $q->where('direction', MessageDirection::Inbound)
            ->orWhereNotIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::dropped())))->exists()) {
            return null;
        }
        $stored = $userId === null ? null : User::query()->whereKey($userId)->value('name');
        $name = is_string($stored) ? trim($stored) : '';
        $signOff = implode(', ', array_filter([$name, $this->beside($name)], fn (?string $part) => $part !== null && $part !== ''));

        return $signOff === '' ? null : $signOff;
    }

    /**
     * Text `$text` první zprávy člena `$userId` do místnosti `$roomId` s podpisem na konci; text, který podpisem už
     * končí (nový návrh téže zprávy), ani text další zprávy se nemění.
     *
     * TODO(#2064 D2): v aplikaci už nemá volajícího (zprávy z nástrojů jsou od #2064 Bářiny, bez podpisu); smazat, nebo
     * použít, až se rozhodne o zprávě řemeslníka jeho slovy.
     */
    public function signed(string $roomId, ?string $userId, string $text): string
    {
        $signOff = $this->signOff($roomId, $userId);

        return $signOff === null || str_ends_with($text, $signOff) ? $text : $text.self::SIGN_OFF_SEPARATOR.$signOff;
    }

    /**
     * @return Builder<RoomMessage>
     */
    private function messages(string $roomId): Builder
    {
        return RoomMessage::query()->where('room_id', $roomId);
    }

    /** Firma v oznámení AI; jméno zastupovaného se porovná, jen když ho známe (má tvary jména). */
    private function principalCompany(AssistantPersona $persona): ?string
    {
        $memberId = Principal::memberId(Company::current()->id);
        $name = $persona->principal()->data() === null || $memberId === null ? null : User::query()->whereKey($memberId)->value('name');

        return $this->beside(is_string($name) ? trim($name) : null);
    }

    /** Firma vedle jména `$name`; `null`, když by jen opakovala jméno („Jan Hájek, Jan Hájek“). */
    private function beside(?string $name): ?string
    {
        $company = trim(Company::current()->name);

        return $company === '' || $company === $name ? null : $company;
    }
}
