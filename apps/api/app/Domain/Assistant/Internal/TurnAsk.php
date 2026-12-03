<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Assistant\TurnAbandoned;
use App\Domain\Conversation\Stream\TextRetracted;
use App\Support\Tenancy\CompanyContext;
use Closure;
use LogicException;

/**
 * Jedno volání modelu v tahu, společné smyčce tahu ({@see TurnLoop}) i strukturovaným tahům
 * ({@see StructuredTurns}): model režimu tahu ({@see TurnModes::modelOf()}) se volá za firmu tahu, průběh jde, kam ho režim streamuje,
 * a odpověď (i selhané volání se záznamem) se uloží jako krok dřív, než se podle ní cokoli provede.
 */
final readonly class TurnAsk
{
    public function __construct(private TurnJournal $journal, private TurnModes $modes) {}

    /**
     * Odpověď tahu bez záznamu volání port nevrátí (selže), takže krok má vždy `model_call_id`.
     * S `$owns` se krok zapíše, jen když tah pořád vlastní svůj subjekt; odpověď tahu, který mezitím
     * převzal jiný požadavek, se nezapíše a volání skončí {@see TurnAbandoned}.
     *
     * @param  (Closure(): bool)|null  $owns  vlastní tah pořád svůj subjekt? `null` = nehlídá se
     * @param  list<string>  $arrivedIds  vstupy z běhu tahu, které volání neslo, v pořadí subjektu; s krokem odpovědi posunou rozsah tahu
     * @param  bool  $streams  posílat průběh, kam ho režim streamuje; vynucená odpověď je JSON, ne text pro člověka
     * @return array{Reply, int} odpověď a pořadí jejího kroku
     *
     * @throws ModelFailed když model selže
     * @throws TurnAbandoned když tah mezitím převzal jiný požadavek
     */
    public function ask(AssistantTurn $turn, Prompt $prompt, ?Closure $owns = null, array $arrivedIds = [], bool $streams = true): array
    {
        $owned = $owns ?? fn (): bool => true;

        try {
            $stream = $streams ? $this->modes->of($turn->mode)->stream($turn) : null;
            $reply = CompanyContext::actingFor($turn->companyId, fn () => $this->modes->modelOf($turn->mode)->reply($prompt, $stream));
        } catch (ModelFailed $failure) {
            if ($failure->callId !== null && $owned()) {
                $this->journal->recordFailure($turn, $failure->callId);
            }

            throw $failure;
        }
        if (! $owned()) {
            throw new TurnAbandoned($turn->id);
        }

        return [$reply, $this->journal->recordReply($turn, $reply->callId ?? throw new LogicException('Odpověď tahu nemá záznam volání.'), $arrivedIds)];
    }

    /**
     * Jádro vrátilo odpověď modelu a její text už odtekl proudem: režim, který streamuje, ho nechá stáhnout
     * ({@see TextRetracted}, #1727). Jediné místo, kudy vrácená odpověď události stažení spouští, ať je důvod
     * vrácení jakýkoli.
     */
    public function retract(AssistantTurn $turn): void
    {
        $stream = $this->modes->of($turn->mode)->stream($turn);

        if ($stream !== null) {
            $stream(new TextRetracted);
        }
    }
}
