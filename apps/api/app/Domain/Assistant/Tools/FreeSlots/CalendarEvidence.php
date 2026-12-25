<?php

namespace App\Domain\Assistant\Tools\FreeSlots;

use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\InputDays;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use JsonException;

/**
 * Podklady kontroly z úspěšných pohledů do volných časů ({@see FreeSlotsTool}, #1208, #1179). Období volání se dělí
 * nejdřívějším začátkem: dny od něj Bára v kalendáři viděla (`calendar_checked`), dny před ním se už nestihnou ověřit
 * a výsledek o volnu v nich nic neříká (`too_late_to_verify`, #714). Mez je `earliest_start`, který volání samo vrátilo
 * modelu ({@see HoldDeadline} přes `AlternativeSlots`), ne nový výpočet, takže podklad říká totéž co výsledek.
 */
final class CalendarEvidence
{
    /**
     * @param  non-empty-list<array{ToolCall, ToolResult}>  $calls
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public static function of(array $calls): array
    {
        $seen = [];
        $late = [];
        foreach ($calls as [$call, $result]) {
            $input = InputDays::range($call);
            $earliest = self::earliest($result);
            if (is_string($input) || $earliest === null) {
                continue;
            }
            $split = self::split($input, $earliest);
            $seen = $split['seen'] === null ? $seen : [...$seen, self::days($split['seen'])];
            $late = $split['late'] === null ? $late : [...$late, self::days($split['late'])];
        }

        return [
            ...($seen === [] ? [] : [['kind' => ClaimCheck::CALENDAR_CHECKED, 'content' => ['tool' => FreeSlotsTool::NAME, 'days' => $seen]]]),
            ...($late === [] ? [] : [['kind' => ClaimCheck::TOO_LATE_TO_VERIFY, 'content' => ['tool' => FreeSlotsTool::NAME, 'days' => $late]]]),
        ];
    }

    /**
     * Období rozdělené dnem `$earliest` (den nejdřívějšího začátku): dny před ním a dny od něj, `null` kde žádné nejsou.
     *
     * @return array{late: array{LocalDate, LocalDate}|null, seen: array{LocalDate, LocalDate}|null}
     */
    public static function split(InputDays $input, LocalDate $earliest): array
    {
        $startsLate = $input->from->compare($earliest) < 0;
        $endsLate = $input->to->compare($earliest) < 0;

        return [
            'late' => $startsLate ? [$input->from, $endsLate ? $input->to : $earliest->previous()] : null,
            'seen' => $endsLate ? null : [$startsLate ? $earliest : $input->from, $input->to],
        ];
    }

    /**
     * @param  array{LocalDate, LocalDate}  $range
     * @return array{from: string, to: string}
     */
    private static function days(array $range): array
    {
        return ['from' => (string) $range[0], 'to' => (string) $range[1]];
    }

    /**
     * Den `earliest_start` z výsledku, jak ho dostal model (čas v pásmu firmy); `null`, když v něm není. S poznámkou za
     * výsledkem ({@see ToolResult::$notes}) text není JSON a podklad chybí: tak to bylo i před #2377, který podklady
     * kontroly nemění. Čtení `$result->content` by ho doplnilo.
     */
    private static function earliest(ToolResult $result): ?LocalDate
    {
        try {
            $decoded = json_decode($result->text(), true, flags: JSON_THROW_ON_ERROR);
            $earliest = is_array($decoded) && is_array($decoded['body'] ?? null) ? $decoded['body']['earliest_start'] ?? null : null;

            return is_string($earliest) ? LocalDate::fromString(substr($earliest, 0, 10)) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }
}
