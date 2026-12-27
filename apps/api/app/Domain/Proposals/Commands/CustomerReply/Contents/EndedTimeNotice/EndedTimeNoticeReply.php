<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\EndedTimeNotice;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PayloadFields;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CancelWithoutMessage\CancelWithoutMessageCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;

/**
 * Jedna zpráva o zrušeném termínu zákazníkovi, kterému Bára podle řemeslníka sama nepíše (#2064; zakladatel 22. 12. 2026:
 * „Tahle jedna zpráva odejde (Doporučeno)“). Kartu s ní zakládá jen zrušení termínu ({@see CancelWithoutMessageCommand}), takže „ano“ platí
 * pro tenhle text a termín `appointment_id` a nic dalšího nepovoluje. „Mluvím jen já“ a „nikdy mu sama nepiš“ jsou zákazy
 * řemeslníka a jeho „ano“ k téhle zprávě je pustí; zákaz kontaktu, který si vyžádal zákazník, ne, ať přijde po vzniku karty,
 * nebo až po „ano“, dokud zpráva čeká ve frontě ({@see CustomerStop::forbidding()}). Zpráva je Bářina, takže ji začne
 * oznámení AI jako každou její. Platí do začátku zrušeného termínu: po něm už zákazníkovi nic neříká.
 */
final readonly class EndedTimeNoticeReply implements ReplyContent
{
    public const string NAME = 'ended_time_notice';

    /** Zrušený termín už měl začít: zpráva o zrušení by přišla pozdě. */
    public const string TOO_LATE = 'Zrušený termín už měl začít, zpráva o zrušení by přišla pozdě.';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $reply, ?string $replyTo): void
    {
        PayloadFields::only($reply, ['text', 'appointment_id'], [], 'invalid_payload');
        PayloadFields::text($reply, 'text', 'invalid_payload');
        PayloadFields::id($reply, 'appointment_id', 'invalid_payload');
    }

    /** Pravidla se berou z kontejneru až tady: příkaz drží registr celý běh workeru. */
    public function refusal(ApprovedCommand $command, array $reply, ?string $replyTo): ?string
    {
        $refused = CustomerStop::refusal($command->subject->id, app(MessageOrigins::class)->of(InitiatedBy::Assistant));
        if ($refused !== null) {
            return $refused->text;
        }
        $id = self::appointmentId($reply);
        // I po vzniku karty: místnost mezitím mohla dostat jiného člověka.
        if (! EndedTimeMessageCommand::belongs($id, $command->subject->id)) {
            return EndedTimeMessageCommand::FOREIGN;
        }

        return EndedTimeMessageCommand::stands($id) ?? (CancelForTradesman::started(self::appointment($id)) ? self::TOO_LATE : null);
    }

    /**
     * Jde pod klíčem příkazu, nejdéle do začátku zrušeného termínu. Drží se podle pravidel Báry až do odeslání, jen zákazy
     * řemeslníka pustilo jeho „ano“.
     */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return [
            'key' => $command->idempotencyKey,
            'valid_until' => self::appointment(self::appointmentId($reply))->startsAt(),
            'held_as_assistant' => true,
            'released_by_tradesman' => true,
        ];
    }

    public function jobId(array $reply): string
    {
        return self::appointment(self::appointmentId($reply))->job_id;
    }

    /** @param  array<string, mixed>  $reply */
    private static function appointmentId(array $reply): string
    {
        return is_string($reply['appointment_id'] ?? null) ? $reply['appointment_id'] : '';
    }

    private static function appointment(string $id): Appointment
    {
        return AggregateLookup::find(Appointment::class, $id);
    }

    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return false;
    }

    public function composedByCode(): bool
    {
        return false;
    }
}
