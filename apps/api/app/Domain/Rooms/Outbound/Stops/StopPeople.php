<?php

namespace App\Domain\Rooms\Outbound\Stops;

use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Čí zákazy ({@see CustomerStop}) drží zprávu vedle zákazů člověka místnosti (#137): příjemce, když jím není (kontaktní
 * osoba v místnosti zákazníka), a u Bářina textu i zákazníků, za které příjemce píše. Zákazy zákazníka platí pro celou
 * jeho věc včetně kontaktní osoby, i když ještě nepsala (zakladatel 23. 12. 2026: „Ano, obojí (Doporučeno)“). Jedna
 * definice pro volání nástroje, schválení karty, zařazení i převzetí.
 *
 * Zpráva nemusí nést, které věci se týká. U textu z `write_customer` ({@see self::ofText()}) proto drží zákazy všech zákazníků,
 * za které příjemce píše. Ve frontě ({@see self::ofQueued()}) jsou i zprávy o jeho vlastní věci (termín, připomínka), tak se
 * tam zákazníci přidají jen k příjemci, který sám zákazník není. TODO(#137): u zprávy s `job_id` by mohla rozhodnout zakázka.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class StopPeople
{
    public function __construct(private InboundRoutes $routes) {}

    /**
     * Bářin vlastní text do místnosti `$roomId` jako odpověď na vstup `$replyToId` ({@see Addressee::recipient()}).
     *
     * @return list<string> lidé vedle člověka místnosti
     */
    public function ofText(string $roomId, ?string $replyToId): array
    {
        return $this->beside($roomId, $replyToId, fn (string $recipient): bool => true);
    }

    /**
     * Zpráva, kterou fronta zařazuje nebo odesílá; `$heldAsAssistant` = zahajuje ji Bára sama.
     *
     * @return list<string> lidé vedle člověka místnosti
     */
    public function ofQueued(string $roomId, ?string $replyToId, bool $heldAsAssistant): array
    {
        return $this->beside($roomId, $replyToId, fn (string $recipient): bool => $heldAsAssistant
            && ! RoleAssignment::query()->where('person_id', $recipient)->where('role', PersonRole::Customer)->exists());
    }

    /** @return list<string> lidé vedle člověka místnosti, kteří drží uloženou zprávu */
    public function ofMessage(RoomMessage $message): array
    {
        return $this->ofQueued($message->room_id, $message->reply_to_id, $message->held_as_assistant);
    }

    /**
     * @param  \Closure(string): bool  $withCustomers  drží zprávu i zákazníci, za které příjemce píše?
     * @return list<string>
     */
    private function beside(string $roomId, ?string $replyToId, \Closure $withCustomers): array
    {
        $recipient = Addressee::recipient(CompanyContext::active(), $roomId, $replyToId)->personId;
        if ($recipient === null) {
            return [];
        }
        $people = [$recipient, ...($withCustomers($recipient) ? $this->routes->customersOf($recipient) : [])];

        return array_values(array_diff(array_unique($people), [RoomCustomer::of($roomId)]));
    }
}
