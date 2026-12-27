<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\DuePackOffer;
use App\Domain\Exports\Messages\Accountants;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\PackOffers;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Nabídka měsíčního balíku účetní, na kterou přišel čas ({@see PackOffers}, #2442): řemeslník dostane kartu „Poslat balík
 * pro účetní?“. Stojí nad balíkem jako oznámení o něm ({@see ExportSubject}): vidí a schválí ji každý člen firmy a přijde
 * o ní oznámení na telefon. Jestli ji založit, posoudí myšlení podle dohod („balík mi nepřipomínej“); skládá ji kód, protože
 * měsíc, balík i adresu určují data. Rozhoduje vždy řemeslník
 * (zakladatel 25. 11. 2026, #72: „Pokaždé se zeptá (Doporučeno)“), takže karta čeká i s dohodou o samostatnosti (#2443).
 *
 * K balíku, který už odešel, měl kartu nebo ho nahradil novější, neřekne nic. Balík, který mezitím zastaral, se sestaví
 * znovu a nabídne se nový. Když poslat není komu, přijde místo karty oznámení o hotovém balíku
 * s otázkou na kontakt.
 */
final readonly class PackOffer implements DuePackOffer
{
    public const string NO_ACCOUNTANT = 'Účetní ale nemám zapsanou: napiš mi její jméno a e-mail.';

    public const string WHICH = 'Účetních ale máš zapsaných víc: napiš mi, které ho mám poslat.';

    /** Proč účetní nejde napsat a na co se zeptat, podle kódu odmítnutí. */
    public const array QUESTIONS = [
        SendAccountantPackCommand::NO_EMAIL => 'Nemám ale její e-mail, na který jde psát: napiš mi ho.',
        SendAccountantPackCommand::REFUSED => 'Zapsaná účetní si ale nepřeje dostávat zprávy: napiš mi, komu ho mám poslat.',
    ];

    public function __construct(
        private Actions $actions,
        private AnnounceExport $announce,
        private SendAccountantPackCommand $command,
    ) {}

    public function open(string $exportId): bool
    {
        return self::isOpen(CompanyExport::query()->findOrFail($exportId));
    }

    public function offer(string $exportId): ?string
    {
        $export = CompanyExport::query()->findOrFail($exportId);
        if (! $this->current($export)) {
            return null;
        }
        $input = $this->input($export);
        if (is_string($input)) {
            $this->announce->readyNotice($export, $input);

            return Proposal::query()->where('type', NoticeType::NAME)->where('subject_type', ExportSubject::NAME)->where('subject_id', $export->id)->first()?->id;
        }
        $key = "export:{$export->id}:offer";
        $payload = ['command' => ['type' => SendAccountantPackCommand::NAME, 'input' => $input]];
        $raised = $this->actions->run(Actor::assistantFor($export->company_id, self::owner($export)), new RaiseProposal(ApprovalType::NAME, ExportSubject::NAME, $export->id, $payload, $key), $key);

        return RaisedProposal::require($raised, "Nabídka balíku pro účetní ({$key})");
    }

    /** Je `$export` balík, který jde teď nabídnout? Místo zahozeného nebo zastaralého se sestaví nový a nabídne se ten. */
    private function current(CompanyExport $export): bool
    {
        if (! self::isOpen($export)) {
            return false;
        }
        if (PackLink::available($export) && ! SharePack::outdated($export)) {
            return true;
        }
        // Odmítnutí je měsíc, ve kterém už není co balit: nabízet není co.
        $this->actions->run(Actor::onBehalfOfTradesman($export->company_id, self::owner($export)), new StartExport($export->kind, LocalDate::fromString((string) $export->month), offer: true), "export:{$export->id}:rebuild");

        return false;
    }

    private static function isOpen(CompanyExport $export): bool
    {
        return Membership::eldestOwner($export->company_id) !== null && SharePack::messageWith($export->id) === null && ! self::carded($export) && ! self::replaced($export);
    }

    private static function owner(CompanyExport $export): string
    {
        return Membership::eldestOwner($export->company_id) ?? throw new LogicException("Firma {$export->company_id} nemá aktivního vlastníka.");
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

    /** Měl už balík kartu poslání, ať dopadla jakkoli? Podruhé se Bára sama neptá. */
    private static function carded(CompanyExport $export): bool
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('payload->command->type', SendAccountantPackCommand::NAME)
            ->where('payload->command->input->export_id', $export->id)->exists();
    }

    /** Je nebo bude za týž měsíc hotový novější balík? Ten se ohlásí sám; neúspěšný ani zaseknutý nic nenahrazuje. */
    private static function replaced(CompanyExport $export): bool
    {
        return CompanyExport::query()->where('kind', $export->kind)->where('month', $export->month)
            ->whereRaw('(created_at, id) > (?, ?)', [$export->created_at, $export->id])->get()
            ->contains(fn (CompanyExport $newer): bool => $newer->state === CompanyExport::READY || $newer->running());
    }
}
