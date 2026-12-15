<?php

namespace App\Domain\Assistant\Decisions\Propose;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SupersedableType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;

/**
 * Karta schválení z tahu, která nahradí starší čekající kartu pro totéž (#1990, zakladatel 13. 12. 2026: „Novější
 * nahradí starou (Doporučeno)“): co smí nahradit, říká druh ({@see ApprovalType::canSupersede()}, dnes karta s odpovědí
 * zákazníkovi). „Totéž“ je týž příkaz na témž subjektu, jako u čekajících karet kostry {@see CommandCards::pending()}.
 * Nahrazení je tentýž krok jako u otázek ({@see SupersedeProposal}): nová karta je nástupce staré, takže slib zákazníkovi
 * „ozve se“ po ní neodejde podruhé (#227, `WaitingForTradesman`). Stažení i založení jsou jeden příkaz pod klíčem volání.
 * Když řemeslník starou mezitím vyřídil, nová nevznikne a výsledek je odmítnutí `already_decided` jako u kostry karet.
 */
final readonly class SupersedingApproval
{
    public function __construct(private Proposals $proposals, private Actions $actions) {}

    /** Založí kartu `$approval`; čeká-li starší karta pro totéž, nahradí ji. */
    public function raise(Actor $actor, RaiseProposal $approval): Result
    {
        $prior = $this->predecessor($actor, $approval);

        return $prior === null ? $this->proposals->raise($actor, $approval) : $this->proposals->supersede($actor, $prior, $approval);
    }

    /** Karta, kterou aktér pod klíčem `$key` už založil nebo jí jinou nahradil (obnovený tah); jinak `null`. */
    public function raised(Actor $actor, string $key): ?Result
    {
        return $this->actions->completed($actor, RaiseProposal::class, $key) ?? $this->actions->completed($actor, SupersedeProposal::class, $key);
    }

    /** Nejnovější čekající karta téhož příkazu na subjektu karty, kterou druh dovolí nahradit; jinak `null`. */
    private function predecessor(Actor $actor, RaiseProposal $approval): ?string
    {
        // Z kontejneru až tady: druhy návrhů vedou přes své moduly zpět k nástrojům tahu, v konstruktoru by vznikl cyklus.
        $type = $approval->type === ApprovalType::NAME ? app(ProposalTypes::class)->get($approval->type) : null;
        if (! $type instanceof SupersedableType || ! $type->canSupersede($approval->payload)) {
            return null;
        }
        $subject = new SubjectRef($approval->subjectType, $approval->subjectId);
        $command = Arr::string($approval->payload, 'command.type');

        return CompanyContext::run((string) $actor->companyId, fn (): ?string => CommandCards::pending($subject, $command, [])
            ->reverse()->first(fn (Proposal $card): bool => $type->canSupersede($card->payload))?->id);
    }
}
