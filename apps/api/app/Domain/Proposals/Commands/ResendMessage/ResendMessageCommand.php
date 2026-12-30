<?php

namespace App\Domain\Proposals\Commands\ResendMessage;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SendsApprovedMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * „Nevím, jestli … došla. Poslat znovu?“ (#36, rozhodnutí zakladatele 3. 11. 2026, bod 5):
 * zprávu ve stavu `unknown`, kterou ani dohledání u poskytovatele nevyjasnilo, po souhlasu
 * řemeslníka zařadí znovu jako nový pokus. Sama nikdy znovu nepošle; zamítnutí ji nechá
 * `unknown`. Stejně „Poslat i tak?“ u zprávy, kterou dispečer stáhl a nechal rozhodnutí na
 * řemeslníkovi (`reason`: e-mail starší 24 h `expired`, zákazník mezitím napsal; viz
 * {@see RequeueMessage}).
 *
 * Vstup jsou jen odkazy `{message_id, person_id, reason?}` (rozhodnutí zakladatele 3. 11. 2026:
 * „Odkazy, větu složí aplikace“); jméno zákazníka se do návrhu nekopíruje.
 *
 * Jen zápis v transakci exekutora (kontrakt {@see DeferredCommand::execute()}): zprávu odešle
 * dispečer odchozích zpráv po commitu.
 *
 * Nový pokus odejde, kdy řemeslník řekl na kartě (#2550); odložený počká na okno zprávy a do té doby jde vrátit. Po odkladu se
 * nepřeověřuje (zakladatel 18. 11. 2026: „Nepřeověřovat“).
 *
 * Zákazník mezitím napsal (#199): nový pokus nevznikne a příkaz skončí odmítnutím s kódem `needs_judgment`
 * ({@see RequeueMessage::NEEDS_JUDGMENT}), ať karta po pravdě řekne, že zpráva znovu neodešla, a v deníku je
 * „zahodil“ s důvodem. Zastavení zapsala akce (podnět k místnosti); co dál, rozhodne úsudek myslícího tahu.
 */
final readonly class ResendMessageCommand implements LabelsKind, SendsApprovedMessage
{
    public const string NAME = 'resend_message';

    /**
     * Důvod neprovedeného souhlasu; Bára ho uslyší jako konec věty „Schváleno, ale nešlo to: …“. Nic neuzavírá:
     * zprávu může myslící tah za chvíli poslat (cesta 1, #199), proto „zatím“ a ne konečný stav.
     */
    public const string NEEDS_JUDGMENT = 'zákazník mezitím napsal, tak zpráva zatím znovu neodešla; rozhodnu podle toho, co napsal.';

    public function __construct(private Actions $actions, private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'opětovné odeslání zprávy';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['message_id', 'person_id'], ['reason'], 'invalid_payload');
        $messageId = PayloadFields::id($input, 'message_id', 'invalid_payload');
        PayloadFields::id($input, 'person_id', 'invalid_payload', nullable: true);
        $reason = array_key_exists('reason', $input) ? PayloadFields::text($input, 'reason', 'invalid_payload') : null;

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Opakované odeslání patří do místnosti.');
        }
        if ($messageId === null || ! $this->outbox->resendable($subject->id, $messageId, $reason)) {
            throw new Rejection('invalid_payload', 'Znovu jde poslat jen odchozí zprávu místnosti, o které se neví, jestli došla, nebo kterou dispečer z uvedeného důvodu stáhl.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::assistant($command->companyId);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{message_id: string} $input */
        $input = $command->input;

        // Nový pokus odejde po konci okna na vrácení jako první zařazení, ne až s další minutou plánovače.
        $result = $this->actions->run($actor, new RequeueMessage($input['message_id'], $command->proposalId, $command->deferred(), $command->sentNow()), $command->idempotencyKey);
        if (RequeueMessage::needsJudgment($result)) {
            return new Result(Outcome::Rejected, $result->invocationId, ['code' => RequeueMessage::NEEDS_JUDGMENT], self::NEEDS_JUDGMENT, $result->replayed);
        }

        return DispatchMessage::afterQueued($command->companyId, $result);
    }

    public function messageWindows(array $input): array
    {
        $window = self::message($input)?->send_window;

        return $window === null ? [] : [$window];
    }

    /** Do kdy zpráva platí, nese ona sama ({@see self::validUntil()}). */
    public function mustKnowBy(array $input): array
    {
        return [];
    }

    public function validUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return self::message($input)?->valid_until;
    }

    /** Nový pokus je pořád tatáž zpráva (`message_id`), ne zpráva návrhu. */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return app(ApprovedMessages::class)->messageHeldUntil(self::messageId($input));
    }

    /** @param  array<string, mixed>  $input */
    private static function message(array $input): ?RoomMessage
    {
        $id = self::messageId($input);

        return Str::isUuid($id) ? RoomMessage::query()->whereKey($id)->where('direction', MessageDirection::Outbound)->first(['id', 'send_window', 'valid_until']) : null;
    }

    /** @param  array<string, mixed>  $input */
    private static function messageId(array $input): string
    {
        return is_string($input['message_id'] ?? null) ? $input['message_id'] : '';
    }
}
