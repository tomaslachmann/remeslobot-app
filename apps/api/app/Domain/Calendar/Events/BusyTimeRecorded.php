<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Řemeslník má v nějaký čas obsazeno: řekl to větou (#313), nebo si v aplikaci nechal volné okno pro sebe (#610).
 * O tom druhém se Bára dozví z rozhovoru ({@see TellsConversation}); co zapsala sama, ví z výsledku nástroje.
 * Verze 2 nese čas od–do s posunem pásma firmy; důvod do události nepatří a nikde se neukládá.
 */
final class BusyTimeRecorded implements TellsConversation
{
    /**
     * Kolik dotčených dní fakta vyjmenují (moje volba, #2241): vstup tahu je nese v každém tahu, dokud je úkon v okně.
     * Další dny výčet vynechá a neřekne to, takže u nich může Bára zopakovat starší větu. Dnes to nenastane, okno z aplikace
     * leží v jednom dni; typ s vícedenním úkonem musí ve faktech říct i to, že výčet není úplný.
     */
    private const int DAYS_LISTED = 14;

    public function name(): string
    {
        return 'calendar.busy_time_recorded';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'busy_time';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id(), 'starts_at' => Field::instant(), 'ends_at' => Field::instant()];
    }

    /**
     * Verze 1 čas nemá a bez něj není co říct. `entry_id` je vstup `cancel_calendar_entry`, volno jde zrušit bez hledání.
     * Vlastníka fakta neuvádějí: obsazeno si zapisuje člen jen sám sobě. `affects` říká dny, kterých se čas týká: co o nich
     * Bára řekla dřív, už nemusí platit ({@see TellsConversation::toldFacts()}).
     */
    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            if ($event->version >= 2) {
                ['starts_at' => $startsAt, 'ends_at' => $endsAt] = $event->payload;
                $days = self::days(IsoTimeRange::instant($startsAt), IsoTimeRange::instant($endsAt));
                $told[$event->id] = ['action' => 'busy_time_recorded', 'entry_id' => $event->aggregateId, 'starts_at' => $startsAt, 'ends_at' => $endsAt, ...($days === [] ? [] : ['affects' => ['days' => $days]])];
            }
        }

        return $told;
    }

    /**
     * Dny, do kterých čas zasahuje, v posunu pásma, se kterým je v události; konec přesně o půlnoci další den nezabírá.
     * Posun je po celou dobu ten ze začátku: obsazení přes změnu času, které končí o místní půlnoci, by na podzim přidalo
     * den navíc. Z aplikace nenastane, okno leží v jednom dni.
     * Nejvýš {@see self::DAYS_LISTED} prvních: delší obsazení si Bára stejně čte nástrojem.
     *
     * @return list<string>
     */
    private static function days(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $days = [];
        for ($day = $from?->startOfDay(); $day !== null && $to !== null && $day < $to && count($days) < self::DAYS_LISTED; $day = $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }
}
