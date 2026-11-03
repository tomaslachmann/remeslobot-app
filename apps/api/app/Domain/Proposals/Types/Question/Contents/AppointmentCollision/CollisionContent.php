<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentCollision;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Proposals\Types\Question\QuestionContent;
use DateTimeImmutable;

/**
 * Dvě čekající podržení na stejný čas (rozhodnutí zakladatele 3 v #27): „Novák i Dvořák chtějí
 * úterý 10:00. Navrhuju: Novák úterý 10:00, Dvořákovi nabídnu středu 9:00 nebo čtvrtek 14:00.“
 *
 * `{"kind": "appointment_collision", "appointment_id": …, "version": …, "kept_appointment_id": …,
 * "kept_version": …, "alternatives": [{"starts_at": …, "ends_at": …}, …]}`; verze termínů v době
 * otázky, aby stará odpověď nezměnila novější čas: `kept_appointment_id` je dřívější
 * podržení, které čas dostane, `appointment_id` pozdější, kterému parťák nabídne `alternatives`
 * (nejvýš 2 volné časy z kalendáře, ISO 8601). Větu složí aplikace. `accept` potvrdí dřívější
 * podržení za řemeslníka; pozdější tím prohraje a uvolní se hned (`lost_collision`, zakladatel
 * 3. 11. 2026, bod 8). Nabídku jiných časů zákazníkovi přinese pravidlo Hlídače v samostatném ticketu.
 * Že čas dostane dřívější podržení, je moje rozhodnutí (implementace) podle příkladu zakladatele.
 */
final readonly class CollisionContent implements QuestionContent
{
    private const string ACCEPT = 'accept';

    private const string DECLINE = 'decline';

    public function name(): string
    {
        return 'appointment_collision';
    }

    public function validate(array $payload, string $code): void
    {
        PayloadFields::only($payload, ['kind', 'appointment_id', 'version', 'kept_appointment_id', 'kept_version', 'alternatives'], [], $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
        PayloadFields::id($payload, 'kept_appointment_id', $code);
        PayloadFields::count($payload, 'kept_version', $code);
        $alternatives = $payload['alternatives'];

        if (! is_array($alternatives) || ! array_is_list($alternatives) || count($alternatives) > 2) {
            throw new Rejection($code, 'Návrh řešení má nejvýš dva jiné časy.');
        }
        foreach ($alternatives as $alternative) {
            /** @var array<string, mixed> $slot */
            $slot = is_array($alternative) ? $alternative : [];
            PayloadFields::only($slot, ['starts_at', 'ends_at'], [], $code);
            $start = self::instant($slot['starts_at'], $code);
            if ($start >= self::instant($slot['ends_at'], $code)) {
                throw new Rejection($code, 'Jiný čas musí mít kladnou délku.');
            }
        }
    }

    public function options(array $payload): array
    {
        return [self::ACCEPT, self::DECLINE];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::ACCEPT
            ? new CommandCall('confirm_appointment', ['appointment_id' => $payload['kept_appointment_id'], 'version' => $payload['kept_version']])
            : null;
    }

    /** @throws Rejection */
    private static function instant(mixed $value, string $code): DateTimeImmutable
    {
        $instant = is_string($value) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $value) : false;

        return $instant !== false ? $instant : throw new Rejection($code, 'Čas musí být ISO 8601 s posunem.');
    }
}
