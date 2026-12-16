<?php

namespace App\Domain\Assistant\Decisions\Propose;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Arr;

/**
 * Karta schválení z tahu, která nahradí starší čekající kartu pro totéž (#1990, zakladatel 13. 12. 2026: „Novější
 * nahradí starou (Doporučeno)“): co smí nahradit, říká druh ({@see ApprovalType::canSupersede()}, dnes karta s odpovědí
 * zákazníkovi). „Totéž“ je týž příkaz na témž subjektu, jako u čekajících karet kostry {@see CommandCards::pending()}.
 * Nahrazení je tentýž krok jako u otázek ({@see SupersedeProposal}): nová karta je nástupce staré, takže slib zákazníkovi
 * „ozve se“ po ní neodejde podruhé (#227, `WaitingForTradesman`). Stažení i založení jsou jeden příkaz pod klíčem volání.
 * Když řemeslník starou mezitím vyřídil, vznikne nová bez předchůdce v témž příkazu: odpověď se neztratí a klíč volání
 * zůstane jednomu příkazu i pro obnovený tah.
 */
final readonly class SupersedingApproval
{
    public function __construct(private Proposals $proposals, private Actions $actions) {}

    /** Založí kartu `$approval`; čeká-li starší karta pro totéž, nahradí ji, ledaže `$replacesWaiting` je `false` ({@see Deferral}). */
    public function raise(Actor $actor, RaiseProposal $approval, bool $replacesWaiting = true): Result
    {
        $prior = $replacesWaiting ? $this->predecessor($actor, $approval) : null;

        return $prior === null
            ? $this->proposals->raise($actor, $approval)
            : $this->actions->run($actor, new SupersedeProposal($prior, $approval, raiseIfDecided: true), $approval->idempotencyKey);
    }

    /** Karta, kterou aktér pod klíčem `$key` už založil nebo jí jinou nahradil (obnovený tah); jinak `null`. */
    public function raised(Actor $actor, string $key): ?Result
    {
        return $this->actions->completed($actor, RaiseProposal::class, $key) ?? $this->actions->completed($actor, SupersedeProposal::class, $key);
    }

    /**
     * Nejnovější čekající karta příkazu `$command` na subjektu `$subject`, kterou nová karta téhož příkazu nahradí; jinak
     * `null`. Tatáž karta je předchůdce nové i to, co tah zákazníka vidí jako svou čekající odpověď. Volá se ve firmě.
     */
    public function waiting(SubjectRef $subject, string $command): ?Proposal
    {
        $type = self::approvals();

        return CommandCards::pending($subject, $command, [])->reverse()->first(fn (Proposal $card): bool => $type->canSupersede($card->payload));
    }

    private function predecessor(Actor $actor, RaiseProposal $approval): ?string
    {
        // Karta z tahu je vždy schválení ({@see ToolRun::approval()}); co z ní nahrazuje starší, říká jen druh.
        if (! self::approvals()->canSupersede($approval->payload)) {
            return null;
        }
        $subject = new SubjectRef($approval->subjectType, $approval->subjectId);

        return CompanyContext::run((string) $actor->companyId, fn (): ?string => $this->waiting($subject, Arr::string($approval->payload, 'command.type'))?->id);
    }

    /** Z kontejneru až tady: druhy návrhů vedou přes své moduly zpět k nástrojům tahu, v konstruktoru by vznikl cyklus. */
    private static function approvals(): ApprovalType
    {
        return app(ApprovalType::class);
    }
}
