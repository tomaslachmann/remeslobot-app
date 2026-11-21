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
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\Morning\MorningResend;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use Carbon\CarbonImmutable;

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
 * V noci nabídne vedle „Poslat“ i „Ráno v …“ ({@see OffersMorning}, #465, rozhodnutí zakladatele 9. 11. 2026:
 * „Ano, nabídnout i u karet“), jen u zprávy, kterou tiché hodiny samy nedrží ({@see MorningResend}): nový
 * pokus pak počká na okno zprávy a do té doby jde vrátit. Ráno se nepřeověřuje (zakladatel 18. 11. 2026:
 * „Nepřeověřovat“). Výpočet se bere z kontejneru až při použití: sahá na svátky, scoped službu, a příkaz
 * drží registr celý běh workeru (`TurnToolsGraphTest`).
 *
 * Zákazník mezitím napsal (#199): nový pokus nevznikne a příkaz skončí odmítnutím s kódem `needs_judgment`
 * ({@see RequeueMessage::NEEDS_JUDGMENT}), ať karta po pravdě řekne, že zpráva znovu neodešla, a v deníku je
 * „zahodil“ s důvodem. Zastavení zapsala akce (podnět k místnosti); co dál, rozhodne úsudek myslícího tahu.
 */
final readonly class ResendMessageCommand implements LabelsKind, OffersMorning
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
        $waits = ($command->answer[self::ANSWER] ?? false) === true;

        $result = $this->actions->run($actor, new RequeueMessage($input['message_id'], $command->proposalId, $waits), $command->idempotencyKey);
        if (RequeueMessage::needsJudgment($result)) {
            return new Result(Outcome::Rejected, $result->invocationId, ['code' => RequeueMessage::NEEDS_JUDGMENT], self::NEEDS_JUDGMENT, $result->replayed);
        }

        return DispatchMessage::afterQueued($command->companyId, $result);
    }

    public function morning(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return app(MorningResend::class)->at($proposal->company_id, self::messageId($input));
    }

    public function ensureMorningPossible(array $input, Proposal $proposal): void
    {
        $window = app(MorningResend::class)->window(self::messageId($input));
        if ($window !== null) {
            app(MorningSend::class)->ensureOpen($proposal->company_id, $window);
        }
    }

    /** Nový pokus je pořád tatáž zpráva (`message_id`), ne zpráva návrhu. */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return app(ApprovedMessages::class)->messageHeldUntil(self::messageId($input));
    }

    /** @param  array<string, mixed>  $input */
    private static function messageId(array $input): string
    {
        return is_string($input['message_id'] ?? null) ? $input['message_id'] : '';
    }
}
