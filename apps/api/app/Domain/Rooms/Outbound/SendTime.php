<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\TemplateAreas\NotForCustomers;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Consent;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Kdy zpráva zákazníkovi odejde (ADR 0051, Čas odeslání zprávy zákazníkovi; #2549): hned, nebo na nejbližší začátek doby,
 * kdy firma zákazníkům píše ({@see QuietHours::opensAt()} nad oknem podle obsahu). Jediné místo pro zařazení, nový pokus,
 * převzetí těsně před odesláním i změnu doby zpráv:
 *
 * | Kdo zprávu pustil | Kdy odejde |
 * |---|---|
 * | zákazník začal (odpověď), nebo člen bez odkladu | hned, i v noci |
 * | člen, který na kartě řekl „hned“, i u zprávy Báry samé | hned, i v noci |
 * | člen s odkladem | začátek doby zpráv |
 * | dohoda místo člena, nebo nikdo (Bára sama) | v době zpráv hned, jinak její začátek |
 *
 * Doba zpráv je o psaní zákazníkům: e-mail účetní, který pustila dohoda, na ni nečeká ({@see NotForCustomers}).
 *
 * Kdo zprávu pustil, nese její úkon (`room_messages.act`, {@see MessageActs}); odpověď zákazníkovi v něm souhlas nemá.
 * Zpráva Báry samé čeká i po souhlasu člena, který čas neřekl (jeho odpověď předala Bára, „Poslat i tak“ po stropu). Hned
 * odejde, jen když na kartě výslovně zvolil „Poslat hned“ ({@see MessageActs::sentNow()}, #2550).
 * Firma je z aktivního kontextu.
 *
 * @phpstan-import-type StoredAct from MessageActs
 */
final readonly class SendTime
{
    public function __construct(private QuietHours $quietHours, private MessageWindows $windows, private MessageOrigins $origins, private TemplateAreas $areas) {}

    /**
     * Do kdy zařazovaná zpráva nebo nový pokus počká, nejdéle do konce platnosti `$validUntil`; `null` = odejde hned.
     *
     * @param  StoredAct|null  $act
     * @param  bool  $deferred  člen odeslání odložil
     *
     * @throws Rejection `initiation_closed`, když má čekat a řemeslník zahajování vypnul
     */
    public function heldUntil(InitiatedBy $initiatedBy, ?array $act, bool $deferred, string $window, CarbonImmutable $now, ?CarbonImmutable $validUntil): ?CarbonImmutable
    {
        $company = Company::current();

        return $deferred || $this->waitsAlways($initiatedBy, $act)
            ? $this->quietHours->heldUntil($company, $now, $this->windows->get($window)->of($company), $validUntil)
            : null;
    }

    /**
     * Od kdy smí zařazená zpráva odejít podle doby zpráv platné teď: `$now`, nebo její nejbližší začátek. Zpráva, která už
     * čekala (`held_until`), se počítá znovu, i když ji odložil člen. Když řemeslník dobu zpráv mezitím vypnul, zpráva,
     * kterou odložil člen, odejde v čase, který zvolil; ostatní nikdy (`null`).
     */
    public function opensAt(RoomMessage $message, CarbonImmutable $now): ?CarbonImmutable
    {
        $always = $this->waitsAlways($message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ."), $message->act);
        if (! $always && $message->held_until === null) {
            return $now;
        }

        return $this->windowOpensAt(Company::current(), (string) $message->send_window, $now) ?? ($always ? null : $message->held_until);
    }

    /**
     * Kdy by v `$now` odešla zpráva s oknem `$window`, která na dobu zpráv čeká: `$now`, nebo nejbližší začátek té doby;
     * `null` = nikdy, řemeslník ji vypnul. Ptá se na to i ten, kdo zprávu teprve chystá.
     */
    public function windowOpensAt(Company $company, string $window, CarbonImmutable $now): ?CarbonImmutable
    {
        return $this->quietHours->opensAt($company, $now, $this->windows->get($window)->of($company));
    }

    /** Je ve firmě noc, kdy Bára zákazníkům sama nepíše ({@see QuietHours::wall()})? */
    public function night(Company $company, CarbonImmutable $now): bool
    {
        return QuietHours::nightOver($company, $now) > $now;
    }

    /** Přišla by zpráva s platností `$validUntil` v `$at` pozdě? Fronta by ji po platnosti stáhla bez otázky. */
    public static function tooLate(CarbonImmutable $at, ?CarbonImmutable $validUntil): bool
    {
        return $validUntil !== null && $validUntil <= $at;
    }

    /**
     * Čeká zpráva na dobu zpráv i bez odkladu? Zpráva Báry samé a zpráva, kterou místo člena pustila dohoda.
     *
     * @param  StoredAct|null  $act
     */
    private function waitsAlways(InitiatedBy $initiatedBy, ?array $act): bool
    {
        if (MessageActs::isSentNow($act)) {
            return false;
        }

        return $this->origins->of($initiatedBy)->heldByQuietHours()
            || (($act['consent'] ?? null) === Consent::Agreement->value && ! $this->areas->find((string) $act['area']) instanceof NotForCustomers);
    }
}
