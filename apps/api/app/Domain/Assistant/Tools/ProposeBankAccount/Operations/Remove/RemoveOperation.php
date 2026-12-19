<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount\Operations\Remove;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\BankAccountOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\ProposeBankAccountTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Actions\RemoveBankAccount;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\RemoveBankAccount\RemoveBankAccountCommand;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Operace `remove` (#1558, „účet u ČSOB už nemám“): živý účet firmy navrhne zrušit kartou
 * {@see RemoveBankAccountCommand} s podpisem. Karta nevznikne a Bára dostane proč: účet firma nemá (nebo už je
 * zrušený), nebo je výchozí a firma má i jiné účty; pak se má zeptat, na který mají zákazníci platit dál, a ten navrhnout
 * jako výchozí. Jediný účet zrušit jde; faktura převodem pak skončí `bank_account_required` jako před prvním účtem.
 */
final readonly class RemoveOperation implements BankAccountOperation
{
    public const string NAME = 'remove';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_HELD = 'Takový účet firma nemá, nebo už je zrušený. Přečti účty přes list_bank_accounts a zeptej se řemeslníka, který myslel.';

    /** `%s` je výchozí účet, pak ostatní. TODO(#746): změna textu pro model bez evalu. */
    public const string DEFAULT_WITH_OTHERS = 'Účet %s je výchozí a firma má i jiné účty (%s). Zeptej se řemeslníka, na který z nich mají zákazníci platit dál, a ten navrhni jako výchozí (operation add, make_default true); zrušit tenhle půjde, až nebude výchozí.';

    public function __construct(private RemoveBankAccountCommand $remove) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': zruší účet, který řemeslník už nemá nebo na něj nechce platby; když číslo neřekl, vezmi ho z list_bank_accounts. Zrušený účet na další doklady nejde, vystavené doklady se nemění';
    }

    public function proposal(CzechAccountNumber $account, ToolCall $call, SubjectRef $subject): Deferral|ToolOutcome
    {
        $held = BankAccount::live()->where('iban', $account->iban->value)->first();
        if ($held === null) {
            return ToolOutcome::error(ProposeBankAccountTool::NOT_PROPOSED.self::NOT_HELD);
        }
        try {
            return ProposeBankAccountTool::card($this->remove, SetDefaultBankAccountCommand::input(Company::current()->version, $held->id), $subject);
        } catch (Rejection $rejection) {
            if ($rejection->reasonCode !== RemoveBankAccount::IS_DEFAULT) {
                throw $rejection;
            }
            $others = BankAccount::listed()->reject(fn (BankAccount $other): bool => $other->id === $held->id)->map(fn (BankAccount $other): string => $other->snapshot()['number']);

            return ToolOutcome::error(ProposeBankAccountTool::NOT_PROPOSED.sprintf(self::DEFAULT_WITH_OTHERS, $held->snapshot()['number'], $others->implode(', ')));
        }
    }

    /** Číslo účtu karty zrušení z uloženého účtu. */
    public function shown(array $input): ?string
    {
        $id = $input['bank_account_id'] ?? null;

        return is_string($id) ? BankAccount::live()->find($id)?->snapshot()['number'] : null;
    }
}
