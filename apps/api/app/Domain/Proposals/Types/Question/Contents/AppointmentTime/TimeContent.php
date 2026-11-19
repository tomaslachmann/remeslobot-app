<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentTime;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Actions\ReleaseReturnedHold;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\RoomReturn;
use App\Support\Time\IsoTimeRange;

/**
 * Jiný čas podržení, který Bára vybrala z rozhovoru a z kalendáře poté, co řemeslník u podržení ťukl „Jiný čas“
 * ({@see RequestContent}; #1073, zakladatel 14. 11. 2026: „Bára navrhne čas sama (Recommended)“): řemeslník ho
 * potvrdí, nebo opraví vlastními slovy. `{"kind": "appointment_time", "appointment_id": …, "version": …,
 * "parts": [{"starts_at": …, "ends_at": …}, …], "held_parts": […]}`; verze je verze podržení v době otázky a
 * `held_parts` jeho čas v té době: po potvrzení ho termín už nemá, a navazující tah ho zákazníkovi říká jako
 * původní (#1184). Větu složí aplikace.
 *
 * `confirm` podržení přesune na nový čas za řemeslníka a termín čeká na zákazníka
 * ({@see ProposeAppointmentTimeCommand}); po provedení ho Bára zákazníkovi nabídne navazujícím tahem. Vlastní slova
 * kód neprovede: dostane je Bára v navazujícím tahu a navrhne podle nich jiný čas novou kartou.
 */
final readonly class TimeContent extends QuestionContentModule
{
    public const string NAME = 'appointment_time';

    private const string CONFIRM = 'confirm';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'appointment_id' => PayloadSchema::ID,
            'version' => PayloadSchema::COUNT,
            'parts' => PayloadSchema::listOf(self::part()),
            'held_parts' => PayloadSchema::listOf(self::part()),
        ]);
    }

    /**
     * Část nového času v seznamu `parts`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function part(): array
    {
        return PayloadSchema::object(['starts_at' => PayloadSchema::DATE_TIME, 'ends_at' => PayloadSchema::DATE_TIME]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
        foreach (['parts', 'held_parts'] as $field) {
            $parts = is_array($payload[$field]) ? $payload[$field] : [];
            if (IsoTimeRange::listFromFields($parts) === null) {
                throw new Rejection($code, 'Části nového i podrženého času potřebují začátek a konec v ISO 8601 s posunem a kladnou délku.');
            }
            foreach ($parts as $part) {
                /** @var array<string, mixed> $fields */
                $fields = is_array($part) ? $part : [];
                PayloadSchema::only($fields, self::part(), $code);
            }
        }
    }

    /** Karta rozhoduje o termínu: k témuž tématu druhá otázka nevznikne (#1181). */
    public function decisionTopic(array $payload): string
    {
        return DecisionTopic::WORK_DATE;
    }

    public function options(array $payload): array
    {
        return [self::CONFIRM];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::CONFIRM
            ? new CommandCall(ProposeAppointmentTimeCommand::NAME, ['appointment_id' => $payload['appointment_id'], 'version' => $payload['version'], 'parts' => $payload['parts']])
            : null;
    }

    public function appointmentIds(array $payload): array
    {
        return [(string) PayloadFields::id($payload, 'appointment_id', 'invalid_payload')];
    }

    /** Nese, co zákazník chce a na co čeká, stejně jako otázka k podržení: předání nahrazuje (#345 Q2). */
    public function replacesHandoff(): bool
    {
        return true;
    }

    /**
     * Potvrzený čas Bára zákazníkovi nabídne, opravu vlastními slovy dostane, aby navrhla jiný (#1073). Že se
     * potvrzení provedlo, než tah vznikne, hlídá spouštěč navazujícího tahu.
     */
    public function relaysAnswer(array $answer): bool
    {
        return Answer::wordsOf($answer) !== null;
    }

    /**
     * Pro navazující tah: na jaký čas se Bára ptala, v pásmu firmy, jak ho karta nese (aplikace větu skládá
     * sama). Zprávou v rozhovoru řemeslníka odpověď není, ani když příkaz selže (review #1081, S2).
     */
    public function relayedQuestion(array $payload): ?string
    {
        $times = self::times($payload['parts'] ?? null);
        $held = self::times($payload['held_parts'] ?? null);
        if ($times === null || $held === null) {
            return null;
        }

        // Potvrzený čas je termín čekající na zákazníka: Bára ho řekne tvrzením `appointment`, ne jako volný (#1184).
        $id = $payload['appointment_id'] ?? null;
        $hint = is_string($id) ? " Když řemeslník potvrdí, čas už je jeho termín čekající na zákazníka (appointment_id {$id}): řekni ho zákazníkovi tvrzením appointment, ne jako volný." : '';

        return "Místo podrženého času {$held}, který ti nevyhovoval, navrhuji zákazníkovi jiný čas: {$times}. Potvrdíš ho (confirm), nebo napíšeš jiný?{$hint}";
    }

    /** Části času, jak je karta nese („začátek až konec“, víc částí spojí „a“); `null`, když nejsou platné. */
    private static function times(mixed $parts): ?string
    {
        if (IsoTimeRange::listFromFields($parts) === null) {
            return null;
        }
        /** @var list<array{starts_at: string, ends_at: string}> $valid ověřené části */
        $valid = $parts;

        return implode(' a ', array_map(fn (array $part) => "{$part['starts_at']} až {$part['ends_at']}", $valid));
    }

    /** Karta zmizí, tak podržení nesmí zůstat viset bez otázky (stejně jako {@see RequestContent}, #692). */
    public function onRoomReturn(array $payload): RoomReturn
    {
        /** @var array{appointment_id: string, version: int} $payload ověřený obsah */
        return RoomReturn::close(new ReleaseReturnedHold($payload['appointment_id'], $payload['version']));
    }
}
