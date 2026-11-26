<?php

namespace App\Domain\Assistant\Tools\BankAccounts;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj `list_bank_accounts` (#1557, „jaký mám účet?“): bankovní účty firmy tahu, číslo, IBAN a který je
 * výchozí. Účty jsou údaje firmy, ne paměť Báry (hranice #1557): přečte je odsud pokaždé, když je potřebuje.
 * Firma vidí jen své účty (RLS). Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 */
final readonly class BankAccountsTool implements Free, TurnTool
{
    public const string NAME = 'list_bank_accounts';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NONE = 'Firma zatím žádný bankovní účet nemá. Faktura převodem bez něj neprojde; zeptej se řemeslníka, na jaký účet mu mají zákazníci platit.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Bankovní účty firmy: číslo, IBAN a který je výchozí (na ten platí zákazníci, je na fakturách a v QR platbě).';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return self::class;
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
        $accounts = CompanyContext::run($run->turn->companyId, fn (): array => BankAccount::query()->orderByDesc('is_default')->orderBy('created_at')->get()
            ->map(fn (BankAccount $account): array => [...$account->snapshot(), 'default' => $account->is_default])->all());

        return $accounts === [] ? new ToolOutcome(self::NONE) : SourcedResult::of(self::NAME, ['accounts' => $accounts]);
    }
}
