<?php

namespace App\Domain\Assistant\Tools\WithdrawProposal;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Společné jádro nástrojů, kterými Bára vezme zpátky svou kartu: v rozhovoru s řemeslníkem ({@see WithdrawProposalTool},
 * #762) a v myšlení ({@see WithdrawOwnProposalTool}, #1171). Najde kartu ve firmě tahu, stáhne ji příkazem pod klíčem
 * volání a po pravdě řekne, proč to nešlo. Čí karta je, hlídá nástroj svým pravidlem, nikdy model.
 */
final readonly class ProposalWithdrawal
{
    public const string ALREADY_DECIDED = 'Tohle už na něj nečeká, o tom rozhodl.';

    public const string ALREADY_WITHDRAWN = 'Tohle už na něj nečeká, už je to vzaté zpátky.';

    /** Karta s nabídkou zrušení: rozhoduje o ní řemeslník, ne Bára. */
    public const string HIS_CALL_NOW = 'Tohle už sama zpátky nevezmeš, teď o tom rozhoduje on.';

    /** Totéž pro ID, které neexistuje, i pro kartu, kterou Bára vidět nesmí. */
    public const string NOT_FOUND = 'Tohle tu nevidím, takže jsi nic zpátky nevzala.';

    public function __construct(private Proposals $proposals) {}

    /** Karta firmy tahu s ID od modelu; ID, které tu neexistuje, i karta jiné firmy (RLS) jsou `null`. */
    public function find(ToolRun $run, mixed $id): ?Proposal
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        return CompanyContext::run($run->turn->companyId, fn (): ?Proposal => Proposal::query()->whereKey(strtolower($id))->first());
    }

    /** Stáhne kartu pod klíčem volání: obnovený tah dostane uložený výsledek. Původ ani viditelnost karty stažení nemění. */
    public function withdraw(ToolRun $run, Proposal $card): Result
    {
        return $this->proposals->withdraw($run->actor(), $card->id, $run->idempotencyKey);
    }

    /** Proč to nešlo, po pravdě: rozhodl, už je to stažené, nebo to teď drží on. */
    public function refused(Result $result): string
    {
        if ($result->rejectionCode('') !== 'already_decided') {
            return self::HIS_CALL_NOW;
        }

        return ($result->data['status'] ?? null) === ProposalStatus::Withdrawn->value ? self::ALREADY_WITHDRAWN : self::ALREADY_DECIDED;
    }
}
