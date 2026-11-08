<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Zákazník termín do lhůty nepotvrdil (rozhodnutí zakladatele 6 v #27): „Novák nepotvrdil úterý
 * 10:00. Uvolnit, nebo ještě počkat?“ `{"kind": "appointment_unconfirmed", "appointment_id": …, "version": …}`;
 * větu složí aplikace z termínu. `release` termín uvolní, `wait` jednou prodlouží lhůtu; když
 * zákazník nepotvrdí ani pak, termín se uvolní sám (zakladatel 3. 11. 2026, bod 7).
 */
final readonly class UnconfirmedContent extends QuestionContentModule
{
    private const string RELEASE = 'release';

    private const string WAIT = 'wait';

    public function name(): string
    {
        return 'appointment_unconfirmed';
    }

    public function payloadSchema(): string
    {
        return PayloadSchema::json($this->shape());
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'appointment_id' => PayloadSchema::ID, 'version' => PayloadSchema::COUNT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
    }

    public function options(array $payload): array
    {
        return [self::RELEASE, self::WAIT];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $command = match ($answer['option'] ?? null) {
            self::RELEASE => 'release_appointment',
            self::WAIT => 'extend_appointment_hold',
            default => null,
        };

        return $command === null ? null : new CommandCall($command, ['appointment_id' => $payload['appointment_id'], 'version' => $payload['version']]);
    }

    public function appointmentIds(array $payload): array
    {
        /** @var list<string> validate() hlídá UUID */
        return [$payload['appointment_id']];
    }
}
