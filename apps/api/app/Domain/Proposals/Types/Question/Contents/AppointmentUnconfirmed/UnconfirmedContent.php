<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentUnconfirmed;

use App\Domain\Actions\PayloadFields;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Zákazník termín do lhůty nepotvrdil (rozhodnutí zakladatele 6 v #27): „Novák nepotvrdil úterý
 * 10:00. Uvolnit, nebo ještě počkat?“ `{"kind": "appointment_unconfirmed", "appointment_id": …, "version": …}`;
 * větu složí aplikace z termínu. `release` termín uvolní, `wait` jednou prodlouží lhůtu; když
 * zákazník nepotvrdí ani pak, termín se uvolní sám (zakladatel 3. 11. 2026, bod 7). S `stays_held: true` Bára termín sama
 * uvolnit nesmí (#2540) a termín zůstane rezervovaný, dokud ho řemeslník neuvolní. Řemeslník smí odpovědět i větou
 * v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1809).
 */
final readonly class UnconfirmedContent extends QuestionContentModule implements AnsweredBySentence
{
    /** Otázka a možnosti pro model u odpovědi větou (review #1855 B1), jako karta v aplikaci (`proposalTexts.appointmentUnconfirmed`). */
    public const string QUESTION = self::CHOICE.'termín se uvolní sám.';

    /** Totéž, když Bára termín sama uvolnit nesmí. */
    public const string QUESTION_STAYS_HELD = self::CHOICE.'zůstane rezervovaný, dokud ho řemeslník neuvolní.';

    private const string CHOICE = 'Zákazník termín nepotvrdil. Uvolnit (release), nebo ještě počkat (wait)? Uvolnit: termín se uvolní. Ještě počkat: termín zůstane podržený a lhůta se jednou prodlouží; když zákazník ani pak nepotvrdí, ';

    private const string RELEASE = 'release';

    private const string WAIT = 'wait';

    public function name(): string
    {
        return 'appointment_unconfirmed';
    }

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'appointment_id' => PayloadSchema::ID, 'version' => PayloadSchema::COUNT], ['stays_held' => ['type' => 'boolean']]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
        ! array_key_exists('stays_held', $payload) || PayloadFields::flag($payload, 'stays_held', $code);
    }

    /** Karta rozhoduje o termínu: k témuž tématu druhá otázka nevznikne (#1181). */
    public function decisionTopic(array $payload): string
    {
        return DecisionTopic::WORK_DATE;
    }

    /** Otázku nepotvrzeného termínu zakládá konzument logu z události termínu, mimo tah, když uvolnění nepovolí dohoda (`UnconfirmedAppointments`). */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    public function options(array $payload): array
    {
        return [self::RELEASE, self::WAIT];
    }

    public function relayedQuestion(array $payload): string
    {
        return ($payload['stays_held'] ?? false) === true ? self::QUESTION_STAYS_HELD : self::QUESTION;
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
        return [(string) PayloadFields::id($payload, 'appointment_id', 'invalid_payload')];
    }
}
