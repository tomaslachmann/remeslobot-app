<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\EndedTimeNotice;

use App\Domain\Actions\PayloadFields;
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
 * řemeslníka a jeho „ano“ k téhle zprávě je pustí; zákaz kontaktu, který si vyžádal zákazník, ne, i když přišel až po
 * vzniku karty. Zpráva je Bářina, takže ji začne oznámení AI jako každou její.
 *
 * TODO(#2064): po sloučení #2161 nesmí tenhle obsah nést příznak `held_as_assistant`: fronta by zprávu, kterou řemeslník
 * právě povolil, zastavila týmž zákazem. Zákaz kontaktu, který přijde až mezi „ano“ a odesláním z fronty, ji pak nezastaví.
 */
final readonly class EndedTimeNoticeReply implements ReplyContent
{
    public const string NAME = 'ended_time_notice';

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

        return $refused === null ? EndedTimeMessageCommand::stands($reply['appointment_id'] ?? null) : $refused->text;
    }

    /** Jde pod klíčem příkazu a platí stále. */
    public function delivery(ApprovedCommand $command, array $reply): array
    {
        return ['key' => $command->idempotencyKey, 'valid_until' => null];
    }

    public function writtenByTradesman(MessageOrigin $origin): bool
    {
        return false;
    }
}
