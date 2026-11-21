<?php

namespace App\Domain\Assistant\Modes\Watcher\Conversation;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\ConversationDelivery;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Support\Tenancy\CompanyContext;

/**
 * Věta Hlídače v Rozhovoru řemeslníka (#1171, zakladatel 18. 11. 2026: „Ano, krátká věta (Recommended)“). Myšlení
 * vlastní rozhovor nemá, tak větu, kterou volání nechává ({@see \App\Domain\Assistant\Tools\ToolOutcome::$conversationNote}), zapíše do rozhovoru
 * zastupovaného člena jako odpověď parťáka, který jedná za něj ({@see ConversationDelivery::appendTo()}). Větu píše
 * model, kód ji jen uloží. Klíč záznamu je odvozený z klíče volání, takže obnovený tah druhou větu nezapíše.
 *
 * TODO(#596): zastupovaný člen je zatím vlastník firmy ({@see Membership::eldestOwner()}), stejně jako u kroku
 * v rozhovoru ({@see \App\Domain\Conversation\Kinds\StepRef\StepEntries::place()}); s přiřazením k zakázce to bude
 * její člen. Firma bez aktivního vlastníka větu nedostane a Bára se to dozví po pravdě ({@see self::NOBODY}).
 */
final readonly class TradesmanNote
{
    /** Doplněk výsledku pro model, když věta v rozhovoru je. */
    public const string LEFT = 'Tvou větu má v rozhovoru.';

    /** Doplněk výsledku pro model, když větu nebylo komu nechat (firma bez aktivního vlastníka). */
    public const string NOBODY = 'Větu ve firmě teď nemá kdo dostat, nikdo ji neuvidí.';

    public function __construct(private ConversationDelivery $delivery) {}

    /** Zapíše větu a vrátí, co o ní říct modelu ({@see self::LEFT} nebo {@see self::NOBODY}); po obnově totéž. */
    public function leave(AssistantTurn $turn, string $callKey, string $text): string
    {
        $owner = CompanyContext::run($turn->companyId, fn (): ?string => Membership::eldestOwner($turn->companyId));

        if ($owner === null) {
            return self::NOBODY;
        }
        $this->delivery->appendTo($turn, strtolower($owner), "{$callKey}:note", TextAssistantKind::NAME, ['text' => $text]);

        return self::LEFT;
    }
}
