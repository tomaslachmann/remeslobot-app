<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Add;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\BankAccountOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Operace `add` (#1557): účet, který firma nemá, navrhne kartou {@see AddBankAccountCommand}; účet, který firma má
 * a má být výchozí („plať mi teď na Fio“), kartou {@see SetDefaultBankAccountCommand}. Karta nevznikne a Bára dostane
 * proč: účet firma už má a výchozí být nemá (Bára nabídne výchozí), už je výchozí, nebo firma výchozí účet má
 * a řemeslník neřekl, jestli má být nový výchozí (Bára se zeptá). První účet firmy je výchozí vždy.
 */
final readonly class AddOperation implements BankAccountOperation
{
    public const string NAME = 'add';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK_DEFAULT = 'Firma už má výchozí účet %s. Zeptej se řemeslníka, jestli mají zákazníci platit na nový účet (make_default true), nebo ho jen přidat (false).';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EXISTS = 'Tenhle účet už firma má, jen není výchozí. Nabídni řemeslníkovi, že na něj můžou zákazníci platit; když bude chtít, pošli ho znovu s make_default true.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ALREADY_DEFAULT = 'Tenhle účet už firma má a zákazníci na něj platí, je výchozí. Není co měnit.';

    public function __construct(private AddBankAccountCommand $add, private SetDefaultBankAccountCommand $setDefault) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': nový účet přidá, účet, který firma už má, nastaví jako výchozí (make_default true)';
    }

    public function proposal(CzechAccountNumber $account, ToolCall $call, SubjectRef $subject): Deferral|ToolOutcome
    {
        $makeDefault = $call->input['make_default'] ?? null;
        $version = Company::current()->version;
        $existing = BankAccount::live()->where('iban', $account->iban->value)->first();
        if ($existing !== null) {
            return match (true) {
                $existing->is_default => ToolOutcome::error(ProposeBankAccountTool::NOT_PROPOSED.self::ALREADY_DEFAULT),
                $makeDefault !== true => ToolOutcome::error(ProposeBankAccountTool::NOT_PROPOSED.self::EXISTS),
                default => ProposeBankAccountTool::card($this->setDefault, SetDefaultBankAccountCommand::input($version, $existing->id), $subject),
            };
        }
        $default = BankAccount::defaultAccount();
        if ($default !== null && ! is_bool($makeDefault)) {
            return ToolOutcome::error(ProposeBankAccountTool::NOT_PROPOSED.sprintf(self::ASK_DEFAULT, $default->snapshot()['number']));
        }

        // První účet firmy je výchozí vždy (akce `AddBankAccount`).
        return ProposeBankAccountTool::card($this->add, AddBankAccountCommand::input($version, $account->formatted(), $default === null || $makeDefault === true), $subject);
    }

    /** Číslo účtu karty přidání; karta změny výchozího jinou kartu přidání nenahrazuje. */
    public function shown(array $input): ?string
    {
        $account = $input['account_number'] ?? null;

        return is_string($account) ? $account : null;
    }
}
