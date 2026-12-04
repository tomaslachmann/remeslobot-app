<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentRequest;

use App\Domain\Actions\PayloadFields;
use App\Domain\Appointments\Actions\ReleaseReturnedHold;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\RoomReturn;

/**
 * Podržení parťáka čeká na řemeslníka (rozhodnutí manažera G1 k #345, tabulka #27): jediná otázka
 * k termínu, „potvrdit, jiný čas, nebo odmítnout“. Položí ji nástroj podržení v tahu, takže patří do
 * subjektu tahu (místnost zákazníka); řemeslník se v ní dozví i o poptávce, kterou nástroj založil
 * (G5). U srážky ji nástroj nepoloží: kartu termínu dá návrh řešení z myšlení (#352, část 4a).
 * `{"kind": "appointment_request", "appointment_id": …, "version": …}`; větu složí aplikace
 * z termínu, verze je verze termínu v době otázky (stará odpověď po novém čase skončí konfliktem).
 *
 * `confirm` termín potvrdí za řemeslníka, `decline` ho odmítne. `propose` ani vlastní slova kód neprovede:
 * spustí navazující tah, ve kterém Bára z rozhovoru a z kalendáře vybere jiný čas a dá ho řemeslníkovi na
 * kartu ({@see TimeContent}; #1073, zakladatel 14. 11. 2026: „Bára navrhne čas sama (Recommended)“), nebo
 * slova řemeslníka zákazníkovi předá jako u jiných karet (#810, review #1081, S3). Po provedeném `decline`
 * dostane zákazník šablonu „ozve se vám sám“ stejnou cestou jako po zamítnuté kartě s odpovědí
 * ({@see self::leavesCustomerWaiting()}; #1073, zakladatel 14. 11. 2026: „Šablona „ozve se vám sám“ (Recommended)“).
 * Řemeslník smí odpovědět i větou v rozhovoru a Bára ji zapíše jako ťuknutí ({@see AnsweredBySentence}, #1604).
 */
final readonly class RequestContent extends QuestionContentModule implements AnsweredBySentence
{
    public const string NAME = 'appointment_request';

    private const string CONFIRM = 'confirm';

    private const string PROPOSE = 'propose';

    private const string DECLINE = 'decline';

    /** Příkaz podle odpovědi; `propose` žádný nemá. */
    private const array COMMANDS = [self::CONFIRM => 'confirm_appointment', self::DECLINE => 'decline_appointment'];

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name()), 'appointment_id' => PayloadSchema::ID, 'version' => PayloadSchema::COUNT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
    }

    /** Karta rozhoduje o termínu: k témuž tématu druhá otázka nevznikne (#1181). */
    public function decisionTopic(array $payload): string
    {
        return DecisionTopic::WORK_DATE;
    }

    public function options(array $payload): array
    {
        return [self::CONFIRM, self::PROPOSE, self::DECLINE];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $option = $answer['option'] ?? null;
        $command = is_string($option) ? self::COMMANDS[$option] ?? null : null;

        return $command === null ? null : new CommandCall($command, ['appointment_id' => $payload['appointment_id'], 'version' => $payload['version']]);
    }

    public function appointmentIds(array $payload): array
    {
        return [(string) PayloadFields::id($payload, 'appointment_id', 'invalid_payload')];
    }

    /**
     * Otázka nese, co zákazník chce (ten čas) a že na to čeká: předání nahrazuje, řemeslník
     * dostane jednu otázku (G1; #345 S3 „otázka z nástroje nahrazuje předání“, Q2).
     */
    public function replacesHandoff(): bool
    {
        return true;
    }

    /**
     * „Jiný čas“ a vlastní slova předá Báře (#1073, #810); potvrzení a odmítnutí mají vlastní cestu (#673, {@see self::leavesCustomerWaiting()}).
     *
     * TODO(#1047): podržení z hovoru (`phone`) navazující tah nemá, karta odpověď nepředá ({@see TurnOrigins::fromCustomer()}).
     */
    public function relaysAnswer(array $answer): bool
    {
        $option = $answer['option'] ?? null;

        return $option === null ? Answer::wordsOf($answer) !== null : $option === self::PROPOSE;
    }

    /** Odmítnuté podržení: zákazník čeká na termín, který nebude, a řemeslník se mu ozve sám (#1073). */
    public function leavesCustomerWaiting(array $answer): bool
    {
        return ($answer['option'] ?? null) === self::DECLINE;
    }

    /** Pro řemeslníka a kontrolu: věc bez názvů možností; ty řemeslník vidí na tlačítkách (#1235). */
    public function plainQuestion(array $payload): string
    {
        return 'Zákazník si podržel termín a čeká na tvoje potvrzení. Potvrdíš ho, mám mu navrhnout jiný čas, nebo ho odmítneš?';
    }

    /**
     * Pro navazující tah: na co se Bára ptala a co znamená možnost, kterou řemeslník ťukl. Aplikace větu skládá
     * sama; zprávou v rozhovoru řemeslníka odpověď není, ani když příkaz selže (review #1081, S2).
     */
    public function relayedQuestion(array $payload): string
    {
        return 'Zákazník si podržel termín a čeká na tvoje potvrzení. Potvrdíš ho (confirm), mám mu navrhnout jiný čas (propose), nebo ho odmítneš (decline)?';
    }

    /** Karta zmizí, tak podržení nesmí zůstat viset bez otázky (rozhodnutí manažera, #692). */
    public function onRoomReturn(array $payload): RoomReturn
    {
        /** @var array{appointment_id: string, version: int} $payload ověřený obsah */
        return RoomReturn::close(new ReleaseReturnedHold($payload['appointment_id'], $payload['version']));
    }
}
