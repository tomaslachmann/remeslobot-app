<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed;

use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadFields;
use App\Domain\Proposals\Types\Question\QuestionContent;

/**
 * Zákazník termín do lhůty nepotvrdil (rozhodnutí zakladatele 6 v #27): „Novák nepotvrdil úterý
 * 10:00. Uvolnit, nebo ještě počkat?“ `{"kind": "appointment_unconfirmed", "appointment_id": …}`;
 * větu složí aplikace z termínu. `release` termín uvolní, `wait` ho nechá držený bez dalšího
 * časovače (co po „počkat“ dál, zakladatel nerozhodl; moje rozhodnutí (implementace)).
 */
final readonly class UnconfirmedContent implements QuestionContent
{
    private const string RELEASE = 'release';

    private const string WAIT = 'wait';

    public function name(): string
    {
        return 'appointment_unconfirmed';
    }

    public function validate(array $payload, string $code): void
    {
        PayloadFields::only($payload, ['kind', 'appointment_id'], [], $code);
        PayloadFields::id($payload, 'appointment_id', $code);
    }

    public function options(array $payload): array
    {
        return [self::RELEASE, self::WAIT];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::RELEASE
            ? new CommandCall('release_appointment', ['appointment_id' => $payload['appointment_id']])
            : null;
    }
}
