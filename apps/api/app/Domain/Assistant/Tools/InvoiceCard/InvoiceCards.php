<?php

namespace App\Domain\Assistant\Tools\InvoiceCard;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\Assistant\Tools\ProposeCompanyDetails\ProposeCompanyDetailsTool;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\CustomerPortal\Messages\PortalLinkSharing;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\RequiredDetails;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\TaxNote;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Commands\Outcome\PortalMessageWording;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Tenancy\CompanyContext;

/**
 * Sdílené založení karty k vystavení (`issue_invoice`) z konceptu faktury (#1160) pro nástroje, které koncept zakládají nebo
 * upravují: faktura z věty (#1506), úprava větou (#1509). Kartu {@see IssueInvoiceCommand} založí nad aktuální verzí
 * konceptu s platebními podmínkami od nástroje ({@see InvoiceTerms}, #1513) a kanálem zákazníka
 * ({@see InvoiceCardInput}); čeká-li na týž koncept
 * karta, nová ji nahradí (`REPLACING document_id`, {@see CommandCards}) a starý souhlas propadne. Modelu řekne částku
 * k úhradě spočítanou kódem, ať ji Bára řekne tak, jak je (vzor dobropisu), a co na faktuře bude chybět
 * (`preview.warnings`). Karta nevznikne nad tím, co fakturou z karty není (neplatné ID, vystavený doklad, dobropis)
 * nebo nemá položky, ani dokud fakturu vystavit nejde (`preview.blockers`; zakladatel 4. 12. 2026 ze živého zkoušení:
 * „chce doplnit věci a potvrdit zároveň, to nedává smysl“): koncept zůstane, čekající karta k němu se stáhne a Bára
 * dostane důvody i čím je doplnit (`REMEDIES`). Po doplnění další volání kartu založí nad týmž konceptem.
 *
 * Úprava položek přímo na kartě (HTTP, #1490) tah ani volání nemá: kartu nahradí mimo tah se stejným vstupem
 * ({@see InvoiceCardInput}), textem a pravidlem důvodů modul `Proposals\CardLines\Invoice\InvoiceCardLines`.
 */
final readonly class InvoiceCards
{
    /** Nová karta nahradí čekající kartu téhož konceptu. */
    public const array REPLACING = ['document_id'];

    public const string NOT_PROPOSED = 'Karta faktury nevznikla: ';

    /**
     * Částka karty a za ní, co se po souhlasu stane se zprávou zákazníkovi ({@see self::SENDS}, {@see self::UNSENT},
     * {@see self::REFUSED}).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string AMOUNT = 'Faktura na kartě je na %s; tuhle částku řekni řemeslníkovi tak, jak je.%s';

    /** Karta s kanálem (#277): souhlas fakturu vystaví i pošle. TODO(#746): změna textu pro model bez evalu. */
    public const string SENDS = ' Po jeho souhlasu se faktura vystaví a odkaz na ni odejde zákazníkovi %s; dokud neschválí, neříkej, že odešla.';

    /** Karta bez kanálu (#277): zákazník nemá kontakt, souhlas fakturu jen vystaví. TODO(#746): změna textu pro model bez evalu. */
    public const string UNSENT = ' Zákazník nemá kontakt, kudy mu fakturu poslat, takže se po souhlasu jen vystaví: řekni to řemeslníkovi a zeptej se ho na kontakt na zákazníka.';

    /** Karta bez kanálu, zákazník řekl „nepište mi“ (#277): souhlas fakturu jen vystaví. TODO(#746): změna textu pro model bez evalu. */
    public const string REFUSED = ' Zákazník řekl, ať mu nepíšeme, takže se faktura po souhlasu jen vystaví a neodejde mu: řekni to řemeslníkovi.';

    /**
     * Karta bez kanálu, zákazník kontakt má, ale teď na něj psát nejde (#2035): souhlas fakturu jen vystaví a odkaz pošle
     * řemeslník sám ({@see PortalLinkSharing}). TODO(#746): změna textu pro model bez evalu.
     */
    public const string UNREACHABLE = ' Zákazník kontakt má, ale teď na něj fakturu poslat nejde, takže se po souhlasu jen vystaví: řekni to řemeslníkovi.'.PortalLinkSharing::SAY;

    /** Co Bára řekne o kartě bez kanálu podle kódu `preview.unsent`; jiný kód je {@see self::UNSENT}. */
    private const array UNSENT_BY_CODE = [
        PortalMessageOutcome::CUSTOMER_REFUSED => self::REFUSED,
        PortalMessageOutcome::UNREACHABLE => self::UNREACHABLE,
    ];

    /** Fakturu vystavit nejde: koncept je uložený, karta ne. TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_ISSUABLE = 'Koncept faktury je uložený na %s. Kartu k vystavení jsem nezaložila, fakturu teď vystavit nejde: %s '
        .'Řekni řemeslníkovi, co chybí, a nic mu nedávej ke schválení, karta k vystavení není. Až to bude doplněné, zavolej týž nástroj znovu se stejnými položkami a karta vznikne nad týmž konceptem.';

    private const string COMPANY_REMEDY = 'Jméno, sídlo a DIČ firmy navrhneš přes '.ProposeCompanyDetailsTool::NAME.', až je řemeslník řekne.';

    /**
     * Čím Bára doplní, co vystavení brání, podle kódu důvodu z `IssueBlockers` (u údajů stran {@see RequiredDetails::REASONS});
     * věta jen jmenuje existující nástroj. Kód bez věty nic nepřidá, důvod sám Bára dostane vždy.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const array REMEDIES = [
        RequiredDetails::SUPPLIER_NAME_MISSING => self::COMPANY_REMEDY,
        RequiredDetails::SUPPLIER_ADDRESS_MISSING => self::COMPANY_REMEDY,
        RequiredDetails::SUPPLIER_VAT_ID_MISSING => self::COMPANY_REMEDY,
        RequiredDetails::SUPPLIER_ICO_MISSING => 'IČO firmy doplníš z registru: sama nabídni, že firmu dohledáš, a zeptej se řemeslníka na IČO nebo jméno firmy. Najdi ji přes '
            .SearchBusinessRegisterTool::NAME.' a navrhni přes '.ProposeCompanyDetailsTool::NAME.' s register_ico; potvrdí to v telefonu (Face ID nebo kód telefonu). '
            .'Když ji registr nevede a je to nová živnost, navrhni IČO, které řemeslník řekl, týmž nástrojem v ico; potvrdí ho stejně. '
            .'Když registr neodpovídá, řekni řemeslníkovi, že fakturu vystavíš, až bude IČO zapsané, a znovu to nezkoušej.',
        RequiredDetails::BUYER_NAME_MISSING => 'Jméno zákazníka ulož přes '.NamePersonTool::NAME.', až ho řemeslník řekne; fakturuje-li se na firmu, navrhni její údaje přes '.ProposeBillingDetailsTool::NAME.'.',
        RequiredDetails::BUYER_VAT_ID_MISSING => 'DIČ zákazníka navrhneš přes '.ProposeBillingDetailsTool::NAME.'.',
        PaymentTerms::BANK_ACCOUNT_REQUIRED => 'Bankovní účet firmy navrhneš přes '.ProposeBankAccountTool::NAME.', až ho řemeslník řekne. Když zákazník platí hotově, pošli propose_invoice znovu s payment_method cash.',
        // Zakladatel 25. 11. 2026: „Zeptat se na sazbu (Doporučeno)“ (#1485).
        // TODO(#746): změna textu pro model bez evalu (úprava s invoice_id a version, #1509).
        DocumentContent::INCOMPLETE => 'Částka konceptu je jen odhad, protože sazba DPH u těch položek není jasná. '.SaidInvoiceLines::ASK_RATE
            .' Až ji řekne, pošli týmž nástrojem s invoice_id a version z výsledku znovu všechny položky a u těchto vat_code.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WITHDRAWN = ' Starší kartu k vystavení téhle faktury jsem stáhla.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WARNED = ' Upozorni řemeslníka: %s';

    private const string FAILED = 'Karta faktury nešla založit';

    public function __construct(private CommandCards $cards, private IssueInvoiceCommand $command, private CardByAgreement $agreement, private IssueByAgreement $issuing) {}

    /**
     * Karta vystavení konceptu `$documentId` s podmínkami `$terms` na subjektu tahu s částkou pro model, nebo proč
     * nevznikla. Obnovený tah druhou kartu nezaloží a řekne částku karty, kterou už založil; čeká-li už stejná karta,
     * řekne její částku a důvody. Má-li se vystavit teď a nic nezbývá na řemeslníka ({@see IssueByAgreement}), rozhodne podepsaná
     * dohoda „faktury vystavuj sama“ ({@see CardByAgreement}, #1617) a částku řekne výsledek vystavení; jinak karta čeká
     * a telefon mu nabídne Face ID nebo kód. Tah obnovený po rozhodnutí dohodou sem nepatří ({@see self::settled()}).
     */
    public function raise(ToolCall $call, ToolRun $run, string $documentId, InvoiceTerms $terms): ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $blocked = null;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $subject, $documentId, $terms, &$blocked): Deferral|ToolOutcome {
            try {
                // Typ a stav konceptu napřed: náhled nad tím, co karta nenabídne, by dal zavádějící důvod.
                $draft = InvoiceCardInput::draft($documentId);
                $input = InvoiceCardInput::of($draft, $terms->method, $terms->dueDays, $terms->bankAccountId, InvoiceCardInput::defaultChannel($draft));
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }
            if (data_get($input, 'preview.blockers') !== []) {
                $blocked = $input;

                return new ToolOutcome('');
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(IssueInvoiceCommand::NAME, $input), agreementFirst: IssueByAgreement::asked($call));
        }, self::FAILED, self::REPLACING);
        if (is_array($blocked)) {
            return $this->notIssuable($run, $subject, $documentId, $blocked);
        }
        // Stejná karta už čeká (nic se nezměnilo): Bára dostane její částku i důvody, které trvají (review #1658 S3).
        $card = $outcome->isError ? null : ($outcome->proposalId ?? CompanyContext::run($run->turn->companyId, fn () => CommandCards::pending($subject, IssueInvoiceCommand::NAME, ['document_id' => [$documentId]])->last()?->id));
        if ($card === null) {
            return $outcome;
        }
        /** @var array<string, mixed> $input vstup uložené karty */
        [$input, $amount] = CompanyContext::run($run->turn->companyId, fn () => [data_get(Proposal::query()->findOrFail($card)->payload, 'command.input'), self::amount($card)]);
        $held = '';
        if (IssueByAgreement::asked($call)) {
            $reason = $this->issuing->heldBy($call, $run, $documentId, new CommandCall(IssueInvoiceCommand::NAME, $input));
            $decided = $reason === null ? $this->agreement->decided($run, $card, $outcome->actionInvocationId) : null;
            if ($decided !== null) {
                return $decided;
            }
            // Proč nerozhodla, je pro Báru fakt, jen když by dohoda jinak platila; bez ní karta čeká jako vždycky.
            $held = $reason !== null && $this->agreement->wouldDecide($run, $card) ? sprintf(IssueByAgreement::HELD, $reason) : '';
        }
        $this->agreement->leftWaiting($run, $card);

        return $outcome->saying($outcome->text.($amount === null ? '' : ' '.$amount).$held);
    }

    /** Vyřídila už kartu z výsledku `$outcome` dohoda? Pak se faktura nemění a otázky k jejím položkám jsou pozdě. */
    public static function answered(ToolOutcome $outcome): bool
    {
        $card = $outcome->proposalId === null ? null : Proposal::query()->find($outcome->proposalId);

        return $card !== null && $card->status !== ProposalStatus::Pending;
    }

    /** Karta, kterou volání `$run` už nechalo vyřídit dohodu (obnovený tah), nebo `null`: koncept je vystavený, další nevznikne. */
    public function settled(ToolRun $run): ?ToolOutcome
    {
        return $this->agreement->resumed($run);
    }

    /**
     * Fakturu vystavit nejde: karta nevznikne a čekající karta k témuž konceptu se stáhne, ať řemeslník neschvaluje,
     * co se nevystaví. Výsledek řekne částku konceptu, důvody, čím je doplnit, a upozornění.
     *
     * @param  array<string, mixed>  $input  vstup karty, která nevznikla ({@see InvoiceCardInput::of()})
     */
    private function notIssuable(ToolRun $run, SubjectRef $subject, string $documentId, array $input): ToolOutcome
    {
        $waiting = CompanyContext::run($run->turn->companyId, fn () => CommandCards::pending($subject, IssueInvoiceCommand::NAME, ['document_id' => [$documentId]]));
        foreach ($waiting as $old) {
            $withdrawn = $this->cards->withdrawn($run, $old->id, '');
            if ($withdrawn?->isError === true) {
                return $withdrawn;
            }
        }
        $blockers = data_get($input, 'preview.blockers');
        $blockers = is_array($blockers) ? $blockers : [];
        $text = sprintf(self::NOT_ISSUABLE, self::spoken($input) ?? '', trim(self::reasons($blockers).' '.self::remedies($blockers)));

        return new ToolOutcome($text.($waiting->isEmpty() ? '' : self::WITHDRAWN).self::warned($input));
    }

    /** Částka karty `$proposalId` s daní, jak ji karta ukazuje; `null`, když ji říct nejde. */
    private static function amount(string $proposalId): ?string
    {
        // Vstup uložené karty, ne argumenty modelu.
        $input = data_get(Proposal::query()->find($proposalId)?->payload, 'command.input');
        $spoken = is_array($input) ? self::spoken($input) : null;
        if ($spoken === null) {
            return null;
        }
        $wording = new PortalMessageWording(self::SENDS, self::UNSENT_BY_CODE, self::UNSENT);
        $sending = (string) $wording->phrase(app(Channels::class), data_get($input, 'channel'), data_get($input, 'preview.unsent'));

        return sprintf(self::AMOUNT, $spoken, $sending).self::warned($input);
    }

    /** Upozornění ze vstupu karty `$input` pro řemeslníka; prázdné, když žádné nenese. Důvody, které vystavení brání, karta nemá ({@see self::notIssuable()}). */
    private static function warned(mixed $input): string
    {
        $warnings = self::reasons(data_get($input, 'preview.warnings'));

        return $warnings === '' ? '' : sprintf(self::WARNED, $warnings);
    }

    /**
     * Částka k úhradě ze vstupu karty s poznámkou o dani, jak ji karta ukazuje; `null`, když ji vstup nenese.
     *
     * @param  array<array-key, mixed>  $card  vstup karty
     */
    private static function spoken(array $card): ?string
    {
        $payable = $card['payable'] ?? null;
        $preview = $card['preview'] ?? null;
        if (! is_int($payable) || ! is_array($preview)) {
            return null;
        }

        return SpokenAmount::of($payable).(TaxNote::of(['vat' => $preview['vat'] ?? null, 'recap' => $preview['recap'] ?? null]) ?? '');
    }

    /**
     * Věty, čím doplnit důvody `$reasons`, v jejich pořadí, každá jednou; prázdné, když k žádnému věta není.
     *
     * @param  array<array-key, mixed>  $reasons
     */
    private static function remedies(array $reasons): string
    {
        $texts = array_map(fn (mixed $reason): ?string => (is_string($code = data_get($reason, 'code')) ? self::REMEDIES[$code] ?? null : null), $reasons);

        return implode(' ', array_unique(array_filter($texts, 'is_string')));
    }

    /** Věty důvodů z karty za sebou; prázdné, když karta žádné nenese. */
    private static function reasons(mixed $reasons): string
    {
        $texts = is_array($reasons) ? array_filter(array_map(fn (mixed $reason) => is_array($reason) ? ($reason['reason'] ?? null) : null, $reasons), 'is_string') : [];

        return implode(' ', $texts);
    }
}
