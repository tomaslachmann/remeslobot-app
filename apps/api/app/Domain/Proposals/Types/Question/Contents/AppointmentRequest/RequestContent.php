<?php

namespace App\Domain\Proposals\Types\Question\Contents\AppointmentRequest;

use App\Domain\Actions\PayloadFields;
use App\Domain\Appointments\Actions\ReleaseReturnedHold;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\RoomReturn;

/**
 * Podržení parťáka čeká na řemeslníka (rozhodnutí manažera G1 k #345, tabulka #27): jediná otázka
 * k termínu, „potvrdit, jiný čas, nebo odmítnout“. Položí ji nástroj podržení v tahu, takže patří do
 * subjektu tahu (místnost zákazníka); řemeslník se v ní dozví i o poptávce, kterou nástroj založil
 * (G5). Se subjektem termínu ji založí i konzument logu místo otázky srážky, kterou složit nejde
 * (chybí dřívější termín), aby čekající podržení nezůstalo bez otázky (fail-closed). `{"kind": "appointment_request", "appointment_id": …, "version": …}`; větu složí aplikace
 * z termínu, verze je verze termínu v době otázky (stará odpověď po novém čase skončí konfliktem).
 *
 * `confirm` termín potvrdí za řemeslníka, `decline` ho odmítne. `propose` kód neprovede: jiný čas
 * vybírá řemeslník sám (návrh jiného času termínu), odpověď vlastními slovy dostane parťák.
 *
 * TODO(#216): pokračování tahu po odpovědi, i na „jiný čas“ vlastními slovy.
 */
final readonly class RequestContent extends QuestionContentModule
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
        /** @var list<string> validate() hlídá UUID */
        return [$payload['appointment_id']];
    }

    /**
     * Otázka nese, co zákazník chce (ten čas) a že na to čeká: předání nahrazuje, řemeslník
     * dostane jednu otázku (G1; #345 S3 „otázka z nástroje nahrazuje předání“, Q2).
     */
    public function replacesHandoff(): bool
    {
        return true;
    }

    /** Karta zmizí, tak podržení nesmí zůstat viset bez otázky (rozhodnutí manažera, #692). */
    public function onRoomReturn(array $payload): RoomReturn
    {
        /** @var array{appointment_id: string, version: int} $payload ověřený obsah */
        return RoomReturn::close(new ReleaseReturnedHold($payload['appointment_id'], $payload['version']));
    }
}
