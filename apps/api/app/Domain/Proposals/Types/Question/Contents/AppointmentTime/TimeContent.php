<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentTime;

use App\Domain\Actions\ActorKind;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Actions\ReleaseReturnedHold;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ConfirmsOfferedTime;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\WarnsTradesman;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Jiný čas podržení, který Bára vybrala z rozhovoru a z kalendáře poté, co řemeslník u podržení ťukl „Jiný čas“
 * ({@see RequestContent}; #1073, zakladatel 14. 11. 2026: „Bára navrhne čas sama (Recommended)“): řemeslník ho
 * potvrdí, nebo opraví vlastními slovy. `{"kind": "appointment_time", "appointment_id": …, "version": …,
 * "parts": [{"starts_at": …, "ends_at": …}, …], "held_parts": […]}`; verze je verze podržení v době otázky a
 * `held_parts` jeho čas v té době: po potvrzení ho termín už nemá, a navazující tah ho zákazníkovi říká jako
 * původní (#1184). Větu složí aplikace. Nepovinné `misses_travel: true` nese jen čas, který řekl sám řemeslník a na který
 * podle výpočtu nestihne cestu: jeho čas platí, karta ho jen upozorní (#143, zakladatel 23. 12. 2026).
 *
 * `confirm` podržení přesune na nový čas za řemeslníka a termín čeká na zákazníka
 * ({@see ProposeAppointmentTimeCommand}). Čas na kartu dala Bára (zakládá ji jen `suggest_other_time` v jejím tahu), takže
 * příkaz nese `chosen_by: assistant` a čas se po souhlasu ověří znovu z kalendáře jako každý čas od Báry (#1709). `assistant` posílá i u času, který řekl
 * sám řemeslník, právě aby se kalendář ověřil znovu; po provedení ho Bára zákazníkovi nabídne navazujícím tahem. Vlastní slova
 * kód neprovede: dostane je Bára v navazujícím tahu a navrhne podle nich jiný čas novou kartou. Řemeslník smí odpovědět
 * i větou v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1604).
 */
final readonly class TimeContent extends QuestionContentModule implements AnsweredBySentence, ConfirmsOfferedTime, WarnsTradesman
{
    public const string NAME = 'appointment_time';

    /** Řemeslník na svůj čas podle výpočtu nestihne cestu; chybí, když ji stihne nebo ji neznáme. */
    private const string MISSES_TRAVEL = 'misses_travel';

    private const string CONFIRM = 'confirm';

    /** Totéž říká karta v mobilu (`proposalTexts.appointmentTime.missesTravel`). */
    private const string TRAVEL_NOTE = 'Podle výpočtu v tomhle čase nestihneš cestu k zákazníkovi nebo od něj.';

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
        ], [self::MISSES_TRAVEL => ['type' => 'boolean']]);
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
        if (array_key_exists(self::MISSES_TRAVEL, $payload)) {
            PayloadFields::flag($payload, self::MISSES_TRAVEL, $code);
        }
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
            ? new CommandCall(ProposeAppointmentTimeCommand::NAME, ['appointment_id' => $payload['appointment_id'], 'version' => $payload['version'], 'parts' => $payload['parts'], 'chosen_by' => ActorKind::Assistant->value])
            : null;
    }

    /** Čas z karty jen u potvrzení tlačítkem; vlastní slova termín nehnou (review #1389 S3). */
    public function confirmedTime(array $payload, array $answer): ?array
    {
        $id = $payload['appointment_id'] ?? null;
        $parts = IsoTimeRange::listFromFields($payload['parts'] ?? null);

        return ($answer['option'] ?? null) === self::CONFIRM && is_string($id) && $parts !== null ? ['appointment_id' => $id, 'parts' => $parts] : null;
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
     * Pro řemeslníka a kontrolu: na jaký čas se Bára ptala, česky v pásmu, které karta nese, bez pokynu pro Báru
     * (#1235). O cestě neříká nic: tohle znění čte i tah, který píše zákazníkovi ({@see self::warnedQuestion()}).
     * Zprávou v rozhovoru řemeslníka odpověď není, ani když příkaz selže (review #1081, S2).
     */
    public function plainQuestion(array $payload): ?string
    {
        return self::asked($payload, '');
    }

    /** Totéž s upozorněním, že na ten čas nestihne cestu (#143); jen do oznámení řemeslníkovi. */
    public function warnedQuestion(array $payload): ?string
    {
        return ($payload[self::MISSES_TRAVEL] ?? false) === true ? self::asked($payload, ' '.self::TRAVEL_NOTE) : null;
    }

    /** @param  array<string, mixed>  $payload */
    private static function asked(array $payload, string $note): ?string
    {
        $sentence = self::sentence($payload, SpokenTime::written(...));

        return $sentence === null ? null : "{$sentence}{$note} Potvrdíš ho, nebo napíšeš jiný?";
    }

    /**
     * Pro navazující tah: věta s přesnými časy z karty (ISO 8601 s posunem, jak je Bára zná z nástrojů) a pokyn, jak
     * Bára potvrzený čas zákazníkovi řekne. Potvrzený čas je termín čekající na zákazníka, domluvený ještě není: nabídne
     * ho tvrzením `accepted_time`, které tady odejde bez druhého schválení, ne jako volný, a zeptá se, jestli se mu hodí
     * (#1184; oprava #1073, varianta A, rozšířené `accepted_time`; review #1389 S2).
     */
    public function relayedQuestion(array $payload): ?string
    {
        $sentence = self::sentence($payload, fn (CarbonImmutable $start, CarbonImmutable $end) => "{$start->format(DATE_ATOM)} až {$end->format(DATE_ATOM)}");
        if ($sentence === null) {
            return null;
        }
        $question = "{$sentence} Potvrdíš ho (confirm), nebo napíšeš jiný?";
        $id = $payload['appointment_id'] ?? null;

        return ! is_string($id) ? $question : "{$question} Když řemeslník potvrdí, čas je termín čekající na zákazníka (appointment_id {$id}), domluvený ještě není: nabídni ho zákazníkovi tvrzením accepted_time a do jeho pole id dej uvedenou hodnotu appointment_id. Nenabízej ho jako volný, zeptej se ho, jestli se mu hodí. Že je domluveno, nepiš.";
    }

    /**
     * Věta o navrženém a podrženém čase; `null`, když části nejsou platné. Části zůstávají v pásmu, které karta nese
     * (`TimeRange` je převádí na UTC).
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(CarbonImmutable, CarbonImmutable): string  $say  jak se řekne jedna část
     */
    private static function sentence(array $payload, callable $say): ?string
    {
        $times = self::parts($payload['parts'] ?? null, $say);
        $held = self::parts($payload['held_parts'] ?? null, $say);

        return $times === null || $held === null ? null : "Místo podrženého času {$held}, který ti nevyhovoval, navrhuji zákazníkovi jiný čas: {$times}.";
    }

    /**
     * Části času, víc částí spojí „a“; `null`, když nejsou platné.
     *
     * @param  callable(CarbonImmutable, CarbonImmutable): string  $say
     */
    private static function parts(mixed $parts, callable $say): ?string
    {
        if (IsoTimeRange::listFromFields($parts) === null || ! is_array($parts)) {
            return null;
        }
        $said = [];
        foreach ($parts as $part) {
            $start = is_array($part) ? IsoTimeRange::instant($part['starts_at'] ?? null) : null;
            $end = is_array($part) ? IsoTimeRange::instant($part['ends_at'] ?? null) : null;
            if ($start === null || $end === null) {
                return null;
            }
            $said[] = $say($start, $end);
        }

        return implode(' a ', $said);
    }

    /** Karta zmizí, tak podržení nesmí zůstat viset bez otázky (stejně jako {@see RequestContent}, #692). */
    public function onRoomReturn(array $payload): RoomReturn
    {
        /** @var array{appointment_id: string, version: int} $payload ověřený obsah */
        return RoomReturn::close(new ReleaseReturnedHold($payload['appointment_id'], $payload['version']));
    }
}
