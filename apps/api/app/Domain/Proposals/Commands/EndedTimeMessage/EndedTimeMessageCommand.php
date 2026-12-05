<?php

namespace App\Domain\Proposals\Commands\EndedTimeMessage;

use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\EndReason;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zpráva zákazníkovi o zrušeném termínu (#1602): druhý krok řetězu karty `cancel_appointment`, po zrušení
 * ({@see CancelForTradesmanCommand}). Jako {@see OfferedTimeMessageCommand} je vlastním krokem jen proto, že
 * `customer_reply` krokem řetězu být nemůže ({@see ChainCommand::SUPPORTED}); zprávu odešle {@see CustomerReplyCommand}
 * jako zprávu na pokyn řemeslníka (původ `tradesman`), stejnou odchozí hranicí a kanálem.
 *
 * Text s časem termínu složil kód při vzniku karty a řemeslník ho schválil; čas skončeného termínu se už nemění. Před
 * odesláním krok ověří jen, že termín skončil tímhle zrušením (domluvený zrušený, nabídka uvolněná za řemeslníka), ne
 * jinak: termín zrušený zákazníkem nebo uvolněný systémem by zpráva popsala nepravdivě, krok vrátí `claims_changed`.
 */
final readonly class EndedTimeMessageCommand implements ChainableCommand
{
    public const string NAME = 'ended_time_message';

    private const string CODE = 'invalid_payload';

    /** Důvody konce, které dává zrušení řemeslníkem (`cancel` domluveného, `release` nabídky). */
    private const array BY_TRADESMAN = [EndReason::Cancelled, EndReason::Released];

    public function __construct(private CustomerReplyCommand $reply) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá.
     *
     * @return array{appointment_id: string, text: string}
     */
    public static function input(string $appointmentId, string $text): array
    {
        return ['appointment_id' => $appointmentId, 'text' => $text];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['appointment_id', 'text'], [], self::CODE);
        $appointmentId = (string) PayloadFields::id($input, 'appointment_id', self::CODE);
        PayloadFields::text($input, 'text', self::CODE);
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Zpráva o zrušeném termínu patří do místnosti zákazníka.');
        }
        try {
            $sameCustomer = AppointmentCustomer::ofAppointment($appointmentId) === RoomCustomer::of($subject->id);
        } catch (ModelNotFoundException) {
            $sameCustomer = false;
        }
        if (! $sameCustomer) {
            throw new Rejection(self::CODE, 'Termín nepatří zákazníkovi místnosti.');
        }
        $this->reply->validate(self::reply($input), $subject);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return $this->reply->actor($command);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{appointment_id: string, text: string} $input ověřený vstup */
        $input = $command->input;
        $appointment = AggregateLookup::find(Appointment::class, $input['appointment_id']);
        if (! in_array($appointment->end_reason, self::BY_TRADESMAN, true)) {
            return new Result(Outcome::Rejected, null, ['code' => CustomerReplyCommand::CLAIMS_CHANGED], 'Termín neskončil zrušením řemeslníka, zpráva by neříkala pravdu.');
        }

        return $this->reply->execute($actor, new ApprovedCommand(
            $command->companyId,
            $command->approvedBy,
            $command->proposalId,
            $command->payloadHash,
            $command->subject,
            self::reply($input),
            $command->answer,
            $command->idempotencyKey,
            $command->signature,
        ));
    }

    /**
     * Vstup `customer_reply` se schváleným textem: zpráva na pokyn řemeslníka, která na nic neodpovídá.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function reply(array $input): array
    {
        return CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => $input['text'] ?? null], null)->input;
    }
}
