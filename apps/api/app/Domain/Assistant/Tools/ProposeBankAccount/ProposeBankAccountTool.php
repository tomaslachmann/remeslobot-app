<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Bankovní účet firmy z rozhovoru `propose_bank_account(account_number, make_default)` (#1557): Bára pošle číslo
 * účtu, jak ho řekl řemeslník, a jestli na něj mají zákazníci platit. Číslo ověří a IBAN dopočítá kód
 * ({@see CzechAccountNumber}), ne model. Účet, který firma nemá, navrhne kartou {@see AddBankAccountCommand}; účet,
 * který firma má a má být výchozí („plať mi teď na Fio“), kartou {@see SetDefaultBankAccountCommand}. Obě karty
 * chtějí vždy podpis zařízení (zakladatel 22. 11. 2026 v #271: „Vždy potvrdit + podpis“), povolení oblasti ho
 * nenahradí. Jen v režimu řemeslník; zákazník účet nemění.
 *
 * Karta nevznikne a Bára dostane proč: neplatné číslo (`invalid_account_number`), účet firma už má a výchozí být nemá
 * (Bára nabídne výchozí), nebo firma už výchozí účet má a řemeslník neřekl, jestli má být nový výchozí (Bára se zeptá).
 * Na firmu čeká nejvýš jedna karta každého příkazu: nová čekající nahradí.
 *
 * TODO(#1561): případ v eval sadě (účet z věty, neplatné číslo, druhý účet a výchozí).
 */
final readonly class ProposeBankAccountTool implements TurnTool
{
    public const string NAME = 'propose_bank_account';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID = ' Řekni řemeslníkovi, že číslo nesedí, a zeptej se na něj znovu, ve tvaru předčíslí-číslo/kód banky.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK_DEFAULT = 'Firma už má výchozí účet %s. Zeptej se řemeslníka, jestli mají zákazníci platit na nový účet (make_default true), nebo ho jen přidat (false).';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EXISTS = 'Tenhle účet už firma má, jen není výchozí. Nabídni řemeslníkovi, že na něj můžou zákazníci platit; když bude chtít, pošli ho znovu s make_default true.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ALREADY_DEFAULT = 'Tenhle účet už firma má a zákazníci na něj platí, je výchozí. Není co měnit.';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi bankovní účet firmy, na který mu platí zákazníci: nový účet přidá, účet, který firma už má, nastaví jako výchozí. '
        .'Pošli číslo účtu přesně, jak ho řekl řemeslník, nic nedopočítávej, a pošli ho hned: číslo ověří kód a řekne ti, jestli nesedí nebo na co se zeptat. Výchozí účet je ten, na který zákazníci platí a který je na fakturách a v QR platbě. '
        .'Zapíše se až po jeho souhlasu s podpisem na kartě, tak mu řekni, že ho má ke schválení. Číslo účtu si nepamatuj, účty má firma a přečteš je přes list_bank_accounts.';

    public function __construct(private CommandCards $cards, private AddBankAccountCommand $add, private SetDefaultBankAccountCommand $setDefault) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'account_number' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Číslo účtu, jak ho řekl řemeslník: předčíslí-číslo/kód banky, třeba 19-2000145399/0800 nebo 2000145399/0800.'],
                'make_default' => ['type' => ['boolean', 'null'], 'description' => 'true: řemeslník řekl, že mají zákazníci platit na tenhle účet; false: řekl, ať ho jen přidáš; null: neřekl to, nehádej.'],
            ],
            'required' => ['account_number'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Karta se skládá ve firmě tahu ({@see CommandCards::raise()}).
        return $this->cards->raise($call, $run, fn (): Deferral|ToolOutcome => $this->proposal($call, $run), self::FAILED, self::REPLACING);
    }

    /** Karta přidání nebo změny výchozího účtu, nebo proč nevznikla. */
    private function proposal(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $makeDefault = $call->input['make_default'] ?? null;
        try {
            $account = CzechAccountNumber::parse(is_string($call->input['account_number'] ?? null) ? $call->input['account_number'] : '');
            $version = Company::current()->version;
            $existing = BankAccount::query()->where('iban', $account->iban->value)->first();
            if ($existing !== null) {
                return match (true) {
                    $existing->is_default => ToolOutcome::error(self::NOT_PROPOSED.self::ALREADY_DEFAULT),
                    $makeDefault !== true => ToolOutcome::error(self::NOT_PROPOSED.self::EXISTS),
                    default => self::card($this->setDefault, SetDefaultBankAccountCommand::input($version, $existing->id), $subject),
                };
            }
            $default = BankAccount::defaultAccount();
            if ($default !== null && ! is_bool($makeDefault)) {
                return ToolOutcome::error(self::NOT_PROPOSED.sprintf(self::ASK_DEFAULT, $default->snapshot()['number']));
            }

            // První účet firmy je výchozí vždy (akce `AddBankAccount`).
            return self::card($this->add, AddBankAccountCommand::input($version, $account->formatted(), $default === null || $makeDefault === true), $subject);
        } catch (InvalidAccountNumber $invalid) {
            return ToolOutcome::error(self::NOT_PROPOSED.$invalid->getMessage().self::INVALID);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
        }
    }

    /**
     * Karta s příkazem, který vstup ověří sám.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection příkaz vstup odmítl
     */
    private static function card(ComposesText $command, array $input, SubjectRef $subject): Deferral
    {
        $command->validate($input, $subject);

        return new Deferral($subject, (string) $command->text($input), new CommandCall($command->name(), $input));
    }
}
