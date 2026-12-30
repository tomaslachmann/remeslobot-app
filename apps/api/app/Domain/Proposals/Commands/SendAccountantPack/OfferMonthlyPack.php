<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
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
use App\Domain\Rules\Authorization\TypeAuthorization;
use Illuminate\Support\Arr;
use LogicException;

/**
 * Hotový měsíční balík nabídne účetní kartou {@see SendAccountantPackCommand} nad balíkem samotným
 * (#2442, #2538): vidí a schválí ji každý člen firmy. Skládá ji kód, protože měsíc, balík i adresu určují data; model
 * nevolá. Smí-li balík, který Bára složila sama, podle dohod i poslat, kartu hned vyřídí dohoda ({@see AnswerCardByAgreement}); jinak čeká, i když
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

    public function __construct(private Actions $actions, private Activities $activities, private SendAccountantPackCommand $command, private TypeAuthorization $authorization) {}

    public function offer(CompanyExport $export): ?string
    {
        // Řemeslník činnost vypnul, zatímco se balík skládal.
        if ($export->self_started && ! $this->activities->enabled(MonthlyPackActivity::NAME)) {
            return null;
        }
        $accountants = Accountants::all();
        if (count($accountants) !== 1) {
            return $accountants === [] ? self::NO_ACCOUNTANT : self::WHICH;
        }
        [$accountant] = $accountants;
        try {
            $address = $this->command->addressOf($accountant);
        } catch (Rejection $rejection) {
            return self::QUESTIONS[$rejection->reasonCode] ?? throw new LogicException("Účetní nejde oslovit: {$rejection->getMessage()}", previous: $rejection);
        }
        $actor = Actor::assistantFor($export->company_id, Membership::eldestOwner($export->company_id) ?? $export->requested_by);
        $key = self::key($export);
        $payload = ['command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export->id, 'person_id' => $accountant->id, 'email' => $address]]];
        $card = RaisedProposal::require($this->actions->run($actor, new RaiseProposal(ApprovalType::NAME, ExportSubject::NAME, $export->id, $payload, $key, quiet: $export->self_started && $this->inform($export, $accountant->id) !== Inform::Alert), $key), "Nabídka balíku pro účetní ({$key})");
        // Kdo si řekl jen o přípravu, o odeslání rozhodne sám. Bez povolení se odpověď odmítne a karta počká na řemeslníka.
        if ($export->self_started) {
            $this->actions->run($actor, new AnswerCardByAgreement($card), "{$key}:agreement");
        }

        return null;
    }

    public function informOfSent(CompanyExport $export, ?string $messageKey): ?Inform
    {
        // Kartu balíku, o který si řekl řemeslník, vyřídí dohoda jen na jeho „pošli“; dozví se to rovnou v rozhovoru.
        $card = $export->self_started ? Proposal::query()->where('idempotency_key', self::key($export))->first() : null;
        if ($card === null || CommandKey::cardId((string) $messageKey) !== $card->id || ! Answer::byAgreement($card->answer ?? [])) {
            return null;
        }

        return $this->inform($export, Arr::string($card->payload, 'command.input.person_id'));
    }

    /** Jak dát podle dohod vědět o poslání balíku účetní `$accountantId`. */
    private function inform(CompanyExport $export, string $accountantId): Inform
    {
        return $this->authorization->decide(Actor::system($export->company_id), SharePack::class, new SharePack($export->id, $accountantId)->targets(), Effect::Outward)->inform;
    }

    private static function key(CompanyExport $export): string
    {
        return "export:{$export->id}:offer";
    }
}
