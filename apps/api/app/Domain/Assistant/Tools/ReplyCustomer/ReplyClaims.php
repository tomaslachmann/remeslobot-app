<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\TurnChannel;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Tvrzení volání `reply_customer` ověřená proti scénáři firmy tahu: jediné místo, kde se druh
 * tvrzení najde a dá oporu. Čte ho krok brány ({@see ClaimsStep}) i nástroj ({@see ReplyCustomerTool}),
 * aby oba rozhodovaly o týchž tvrzeních. Firma je vždy z tahu, nikdy z tvrzení modelu.
 */
final readonly class ReplyClaims
{
    public function __construct(private ClaimKinds $kinds, private Script $script, private RiskPolicy $risk) {}

    /**
     * Scénář tahu a tvrzení volání v pořadí odpovědi: druh (`null` = druh, který registr nezná)
     * a opora (`null` = tvrzení oporu nemá).
     *
     * @return array{ScriptContent, list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>}
     */
    public function of(ToolCall $call, AssistantTurn $turn): array
    {
        // Druh smí číst i data firmy mimo scénář (#624), proto běží v kontextu firmy tahu.
        return CompanyContext::run($turn->companyId, function () use ($call, $turn): array {
            $script = $this->script->for($turn->companyId, RoomCustomer::of($turn->subjectId), TurnChannel::of($turn), $turn->startedAt);
            $resolved = [];

            foreach (self::claims($call) as $claim) {
                $name = $claim['kind'] ?? null;
                $kind = is_string($name) ? $this->kinds->find($name) : null;
                $resolved[] = ['claim' => $claim, 'kind' => $kind, 'support' => $kind?->support($claim, $script)];
            }

            return [$script, $resolved];
        });
    }

    /**
     * Nejpřísnější rozhodnutí tříd rizika druhů tvrzení ({@see ClaimKind::riskType()}) za aktéra
     * v rozsahu zákazníka `$personId`; `null` = žádné tvrzení, nebo některé bez opory (o odpovědi
     * pak rozhodne nástroj podle druhu). Podle druhu se nevětví.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved  z {@see of()}
     */
    public function decision(array $resolved, Actor $actor, ?string $personId): ?RiskDecision
    {
        $strictest = null;

        foreach ($resolved as ['kind' => $kind, 'support' => $support]) {
            if ($kind === null || $support === null) {
                return null;
            }
            $decision = $this->risk->decide($actor, $kind->riskType(), $personId);
            $strictest = $strictest === null || $decision->stricterThan($strictest) ? $decision : $strictest;
        }

        return $strictest;
    }

    /**
     * Tvrzení, jak je poslal model (tvar hlídá strict schéma nástroje). Pořadí drží čísla `{claim:n}`,
     * proto se nic nevynechá: co není objekt, je tvrzení bez druhu.
     *
     * @return list<array<string, mixed>>
     */
    public static function claims(ToolCall $call): array
    {
        $claims = $call->input['claims'] ?? null;

        /** @var list<array<string, mixed>> */
        return is_array($claims) ? array_values(array_map(fn (mixed $claim): array => is_array($claim) ? $claim : [], $claims)) : [];
    }
}
