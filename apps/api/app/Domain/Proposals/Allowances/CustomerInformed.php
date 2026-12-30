<?php

namespace App\Domain\Proposals\Allowances;

use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Dozví se zákazník o úkonu karty včas, kdyby ji místo řemeslníka vyřídila dohoda (#2549)? Zpráva, kterou pustí dohoda, čeká na
 * dobu zpráv ({@see SendTime}). Když ta nikdy nezačne (řemeslník ji vypnul), nebo začne až po čase, o kterém zpráva mluví
 * (zrušení středečních 7:00 by přišlo v 8:00), dohoda kartu nevyřídí: úkon by proběhl a zákazník by o něm nevěděl. Karta
 * čeká na řemeslníka, jehož zpráva na dobu zpráv nečeká. Firma je z aktivního kontextu.
 *
 * Bere se z kontejneru až při volání: doba zpráv sahá na svátky, scoped službu, a nástroje tahu žijí celý běh workeru.
 */
final readonly class CustomerInformed
{
    public function __construct(private DeferredCommands $commands, private SendTime $sendTime, private RoomTimeline $timeline) {}

    public function inTime(CommandCall $call): bool
    {
        $command = $this->commands->find($call->name);
        if (! $command instanceof InformsCustomer) {
            return true;
        }
        $now = $this->timeline->clock();
        // Zpráva jde nejdřív po okně na vrácení; doba zpráv může skončit v něm.
        $ready = $now->addSeconds(UndoWindow::SECONDS);
        // Čas, který už začal, zpráva nezmešká čekáním.
        $times = array_filter($command->mustKnowBy($call->input), fn (CarbonImmutable $time): bool => $time > $now);

        return array_all($command->messageWindows($call->input), function (string $window) use ($ready, $times): bool {
            $opensAt = $this->sendTime->windowOpensAt(Company::current(), $window, $ready);

            return $opensAt !== null && ($opensAt <= $ready || ! array_any($times, fn (CarbonImmutable $time): bool => MorningSend::tooLate($opensAt, $time)));
        });
    }
}
