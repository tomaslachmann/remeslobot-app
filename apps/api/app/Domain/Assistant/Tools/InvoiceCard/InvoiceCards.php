<?php

namespace App\Domain\Assistant\Tools\InvoiceCard;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\TaxNote;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Sdílené založení karty „Vystavit a poslat“ z konceptu faktury (#1160) pro nástroje, které koncept zakládají nebo
 * upravují: faktura z věty (#1506), úprava větou (#1509). Kartu {@see IssueInvoiceCommand} založí nad aktuální verzí
 * konceptu s výchozími platebními podmínkami a kanálem zákazníka ({@see InvoiceCardInput}); čeká-li na týž koncept
 * karta, nová ji nahradí (`REPLACING document_id`, {@see CommandCards}) a starý souhlas propadne. Modelu řekne částku
 * k úhradě spočítanou kódem, ať ji Bára řekne tak, jak je (vzor dobropisu), a hned i co vystavení brání
 * (`preview.blockers`) a co na faktuře bude chybět (`preview.warnings`), aby se doptala před souhlasem. Karta
 * nevznikne jen nad tím, co fakturou z karty není (neplatné ID, vystavený doklad, dobropis) nebo nemá položky.
 *
 * TODO(#1490): úprava řádků z karty (HTTP) karta nemá tah ani volání; potřebuje založení mimo tah se stejným
 * nahrazením a použije {@see InvoiceCardInput} i tenhle modul místo vlastní kopie.
 * TODO(#1513): lhůtu a způsob platby navrhne Bára; dnes jsou výchozí.
 */
final readonly class InvoiceCards
{
    /** Nová karta nahradí čekající kartu téhož konceptu. */
    public const array REPLACING = ['document_id'];

    public const string NOT_PROPOSED = 'Karta faktury nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AMOUNT = 'Faktura na kartě je na %s%s; tuhle částku řekni řemeslníkovi tak, jak je. Zákazníkovi zatím nic neodchází.';

    /**
     * Důvody jsou na kartě snímek (#1160): po doplnění údaje se karta musí založit znovu, jinak důvod na ní zůstane.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string BLOCKED = ' Fakturu zatím nepůjde vystavit: %s Doptej se řemeslníka, než ji schválí. Až to doplní, zavolej týž nástroj znovu se stejnými položkami: důvod zůstane na kartě, dokud ji nezaložíš znovu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WARNED = ' Upozorni řemeslníka: %s';

    private const string FAILED = 'Karta faktury nešla založit';

    public function __construct(private CommandCards $cards, private IssueInvoiceCommand $command) {}

    /**
     * Karta vystavení konceptu `$documentId` na subjektu tahu s částkou pro model, nebo proč nevznikla. Obnovený tah
     * druhou kartu nezaloží a řekne částku karty, kterou už založil; čeká-li už stejná karta, řekne její částku a důvody.
     */
    public function raise(ToolCall $call, ToolRun $run, string $documentId): ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $outcome = $this->cards->raise($call, $run, function () use ($subject, $documentId): Deferral|ToolOutcome {
            try {
                // Typ a stav konceptu napřed: náhled nad tím, co karta nenabídne, by dal zavádějící důvod.
                $draft = InvoiceCardInput::draft($documentId);
                $input = InvoiceCardInput::of($draft, channel: InvoiceCardInput::defaultChannel($draft));
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(IssueInvoiceCommand::NAME, $input));
        }, self::FAILED, self::REPLACING);
        // Stejná karta už čeká (nic se nezměnilo): Bára dostane její částku i důvody, které trvají (review #1658 S3).
        $card = $outcome->isError ? null : ($outcome->proposalId ?? CompanyContext::run($run->turn->companyId, fn () => CommandCards::pending($subject, IssueInvoiceCommand::NAME, ['document_id' => [$documentId]])->last()?->id));
        $amount = $card === null ? null : CompanyContext::run($run->turn->companyId, fn () => self::amount((string) $card));

        return $amount === null ? $outcome : $outcome->saying($outcome->text.' '.$amount);
    }

    /** Částka karty `$proposalId` s daní, jak ji karta ukazuje; `null`, když ji říct nejde. */
    private static function amount(string $proposalId): ?string
    {
        // Vstup uložené karty, ne argumenty modelu.
        $card = Proposal::query()->find($proposalId)?->payload;
        $payable = data_get($card, 'command.input.payable');
        $preview = data_get($card, 'command.input.preview');
        if (! is_int($payable) || ! is_array($preview)) {
            return null;
        }
        $amount = sprintf(self::AMOUNT, SpokenAmount::of($payable), TaxNote::of(['vat' => $preview['vat'] ?? null, 'recap' => $preview['recap'] ?? null]) ?? '');
        $blockers = self::reasons($preview['blockers'] ?? null);
        $warnings = self::reasons($preview['warnings'] ?? null);

        return $amount.($blockers === '' ? '' : sprintf(self::BLOCKED, $blockers)).($warnings === '' ? '' : sprintf(self::WARNED, $warnings));
    }

    /** Věty důvodů z karty za sebou; prázdné, když karta žádné nenese. */
    private static function reasons(mixed $reasons): string
    {
        $texts = is_array($reasons) ? array_filter(array_map(fn (mixed $reason) => is_array($reason) ? ($reason['reason'] ?? null) : null, $reasons), 'is_string') : [];

        return implode(' ', $texts);
    }
}
