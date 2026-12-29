<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;

/**
 * Nástroj, který bráně sám řekne účinek a cíle volání, jako to o sobě říká akce ({@see HasTargets}, ADR 0051): brána pak
 * rozhoduje o témž úkonu jako fronta a dohoda na kterékoli entitě se uplatní dřív, než nástroj začne pracovat.
 */
interface HasCallTargets extends TurnTool
{
    public function effect(): Effect;

    /**
     * Entity, kterých se volání `$call` týká, ze záznamů firmy tahu; ID od modelu se jen dohledá.
     *
     * Prázdný seznam znamená „týká se celé firmy“: rozhodují jen dohody firmy a její povolení volání pustí. Nástroj, který
     * záznam volání nenajde, proto nesmí mlčky vrátit `[]` a pak něco provést: vyhodí výjimku, nebo volání bez záznamu
     * (subjekt tahu zmizel) sám odmítne.
     *
     * @return list<Target>
     */
    public function callTargets(ToolCall $call, AssistantTurn $turn): array;
}
