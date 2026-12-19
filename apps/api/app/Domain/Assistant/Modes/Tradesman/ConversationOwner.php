<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Uživatel, s nímž parťák v režimu `tradesman` mluví a za kterého jedná: vlastník rozhovoru, který
 * je subjektem tahu, ověřený aktivním členstvím ve firmě tahu (z #212: `Actor::assistantFor` ID
 * neověřuje a dává parťákovi práva uživatele). Bez členství tah dál nejde.
 */
final class ConversationOwner
{
    /** @throws LogicException rozhovor nepatří aktivnímu členovi firmy tahu */
    public static function of(AssistantTurn $turn): string
    {
        return self::active($turn->companyId, $turn->subjectId) ?? throw new LogicException("Rozhovor tahu {$turn->id} nepatří aktivnímu členovi firmy.");
    }

    /** Členství vlastníka rozhovoru (čte ho jednou, ať ho tah nenačítá znovu); @throws LogicException jako {@see of()} */
    public static function membership(AssistantTurn $turn): Membership
    {
        return CompanyContext::run($turn->companyId, fn () => Membership::activeFor($turn->subjectId))
            ?? throw new LogicException("Rozhovor tahu {$turn->id} nepatří aktivnímu členovi firmy.");
    }

    /** Vlastník rozhovoru `$userId`, když je aktivním členem firmy `$companyId`, jinak `null`. */
    public static function active(string $companyId, string $userId): ?string
    {
        $member = CompanyContext::run($companyId, fn () => Membership::activeFor($userId)?->user_id);

        return is_string($member) ? strtolower($member) : null;
    }
}
