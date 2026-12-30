<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackActivity;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackOffer;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Execution\CommandKey;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Authorization\Inform;
use LogicException;

/**
 * Měsíční balík, který Bára složila sama, nabídne účetní kartou {@see SendAccountantPackCommand} nad balíkem samotným
 * (#2442, #2538): vidí a schválí ji každý člen firmy. Skládá ji kód, protože měsíc, balík i adresu určují data; model
 * nevolá. Smí-li ho podle dohod poslat sama, kartu hned vyřídí dohoda ({@see AnswerCardByAgreement}); jinak čeká, i když
 * řemeslník psaní účetní zakázal. Bez jediné účetní s e-mailem karta nejde složit a vrátí se otázka.
 */
final readonly class OfferMonthlyPack implements MonthlyPackOffer
{
    public const string NO_ACCOUNTANT = 'Účetní ale nemám zapsanou: napiš mi její jméno a e-mail.';

    public const string WHICH = 'Účetních ale máš zapsaných víc: napiš mi, které ho mám poslat.';

    /** Proč účetní nejde napsat a na co se zeptat, podle kódu odmítnutí. */
    private const array QUESTIONS = [
        SendAccountantPackCommand::NO_EMAIL => 'Nemám ale e-mail účetní, na který jde psát: napiš mi ho.',
        SendAccountantPackCommand::REFUSED => 'Zapsaná účetní si ale nepřeje dostávat zprávy: napiš mi, komu ho mám poslat.',
    ];

    public function __construct(private Actions $actions, private Activities $activities, private SendAccountantPackCommand $command) {}

    public function offer(CompanyExport $export, Inform $inform): ?string
    {
        // Řemeslník činnost vypnul, zatímco se balík skládal.
        if (! $this->activities->enabled(MonthlyPackActivity::NAME)) {
            return null;
        }
        $input = $this->input($export);
        if (is_string($input)) {
            return $input;
        }
        $actor = Actor::assistantFor($export->company_id, Membership::eldestOwner($export->company_id) ?? $export->requested_by);
        $key = self::key($export);
        $payload = ['command' => ['type' => SendAccountantPackCommand::NAME, 'input' => $input]];
        $card = RaisedProposal::require($this->actions->run($actor, new RaiseProposal(ApprovalType::NAME, ExportSubject::NAME, $export->id, $payload, $key, agreementFirst: true, quiet: $inform !== Inform::Alert), $key), "Nabídka balíku pro účetní ({$key})");
        // Bez povolení se odpověď odmítne a karta počká na řemeslníka.
        $this->actions->run($actor, new AnswerCardByAgreement($card), "{$key}:agreement");

        return null;
    }

    public function sentByAgreement(CompanyExport $export, ?string $messageKey): bool
    {
        $card = Proposal::query()->where('idempotency_key', self::key($export))->first();

        return $card !== null && CommandKey::cardId((string) $messageKey) === $card->id && Answer::byAgreement($card->answer ?? []);
    }

    private static function key(CompanyExport $export): string
    {
        return "export:{$export->id}:offer";
    }

    /** @return array{export_id: string, person_id: string, email: string}|string vstup karty, nebo otázka, bez které kartu složit nejde */
    private function input(CompanyExport $export): array|string
    {
        $accountants = Accountants::all();
        if (count($accountants) !== 1) {
            return $accountants === [] ? self::NO_ACCOUNTANT : self::WHICH;
        }
        try {
            return ['export_id' => $export->id, 'person_id' => $accountants[0]->id, 'email' => $this->command->addressOf($accountants[0])];
        } catch (Rejection $rejection) {
            return self::QUESTIONS[$rejection->reasonCode] ?? throw new LogicException("Účetní nejde oslovit: {$rejection->getMessage()}", previous: $rejection);
        }
    }
}
