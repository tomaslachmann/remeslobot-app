<?php

namespace App\Domain\Proposals\Commands\CancelWithoutMessage;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\Appointment\AppointmentCommand;
use App\Domain\Proposals\Commands\Appointment\PreviousTime;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\EndedTimeNotice\EndedTimeNoticeReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;

/**
 * Zrušení termínu u zákazníka, kterému podle řemeslníka Bára sama nepíše („mluvím jen já“, „nikdy mu sama nepiš“, #2064):
 * termín skončí jako u {@see CancelForTradesman}, zákazníkovi nic neodejde a vznikne otázka na jednu zprávu o něm
 * ({@see self::askForNotice()}; zakladatel 22. 12. 2026 k „ano, napiš mu“: „Tahle jedna zpráva odejde (Doporučeno)“). Otázka vzniká až
 * po zrušení, takže se „ano“ ke zrušení a „ano“ ke zprávě nepletou. Zprávu (`text`) napsala Bára při volání nástroje
 * a prošla kontrolou proti jeho slovům; `question` je věta nad kartou.
 *
 * Zrušení a otázka jsou jeden celek: když otázku založit nejde, zrušení se vrátí a příkaz odmítne s důvodem. Kartu
 * zrušení smí schválit dohoda o termínech ({@see GrantedByAgreement}), zprávu ne: na ni odpoví řemeslník.
 */
final readonly class CancelWithoutMessageCommand extends AppointmentCommand implements GrantedByAgreement, ReportsOutcome
{
    public const string NAME = 'cancel_without_message';

    /** Doplněk výsledku zrušení. TODO(#746): text pro model bez evalu. */
    public const string NOTE = 'Zákazníkovi o zrušení nic neodešlo. Zpráva pro něj je připravená a čeká na slovo řemeslníka: má mu tahle jedna odejít, nebo mu dá vědět sám?';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup příkazu: jediné místo, kde se skládá.
     *
     * @return array{appointment_id: string, version: int, previous_parts: list<array{starts_at: string, ends_at: string}>, text: string, question: string}
     */
    public static function input(Appointment $appointment, Timezone $timezone, string $text, string $question): array
    {
        return [
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            PreviousTime::FIELD => PreviousTime::of($appointment, $timezone),
            'text' => $text,
            'question' => $question,
        ];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        parent::validate($input, $subject);
        PreviousTime::validate($input);
        PayloadFields::text($input, 'text', 'invalid_payload');
        PayloadFields::text($input, 'question', 'invalid_payload');
    }

    protected function optionalFields(): array
    {
        return [PreviousTime::FIELD, 'text', 'question'];
    }

    public function grantedActions(array $input): array
    {
        /** @var array{appointment_id: string, version: int} $input ověřený vstup */
        return [$this->action($input['appointment_id'], $input['version'], [])];
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            return Transaction::run(function () use ($actor, $command): Result {
                $cancelled = parent::execute($actor, $command);
                if ($cancelled->ok()) {
                    $this->askForNotice($command);
                }

                return $cancelled;
            });
        } catch (Rejection $rejection) {
            return Result::rejected($rejection);
        }
    }

    public function outcomeNote(Result $result): string
    {
        return self::NOTE;
    }

    /**
     * Otázka, jestli má odejít jedna zpráva: karta `customer_reply` s hotovým zněním v téže místnosti. Povolení je tahle
     * karta sama: „ano“ pošle právě její zprávu o právě tomhle termínu ({@see EndedTimeNoticeReply}), zákaz pro ostatní
     * zprávy platí dál. Nese tah karty zrušení, takže patří do téhož rozhovoru a jeho původ `tradesman` doloží
     * ({@see ReplyRoute::origin()}).
     *
     * @throws Rejection když kartu založit nejde
     */
    private function askForNotice(ApprovedCommand $command): void
    {
        /** @var array{appointment_id: string, text: string, question: string} $input ověřený vstup */
        $input = $command->input;
        $turnId = CompanyContext::run($command->companyId, fn (): mixed => Proposal::query()->whereKey($command->proposalId)->value('turn_id'));
        $reply = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => $input['text'], 'appointment_id' => $input['appointment_id']], null, EndedTimeNoticeReply::NAME);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém je i tenhle.
        $raised = app(Proposals::class)->raise(Actor::assistantFor($command->companyId, $command->approvedBy), new RaiseProposal(
            ApprovalType::NAME,
            $command->subject->type,
            $command->subject->id,
            ApprovalPayload::of($input['question'], $reply),
            "{$command->idempotencyKey}:notice",
            turnId: is_string($turnId) ? $turnId : null,
            followsId: $command->proposalId,
            about: About::card(),
        ));
        if (! $raised->ok()) {
            throw new Rejection($raised->rejectionCode('rejected'), "Termín se nezrušil, zprávu o zrušení nešlo připravit. {$raised->reason}");
        }
    }

    protected function action(string $appointmentId, int $version, array $related): Action
    {
        return new CancelForTradesman($appointmentId, $version);
    }
}
