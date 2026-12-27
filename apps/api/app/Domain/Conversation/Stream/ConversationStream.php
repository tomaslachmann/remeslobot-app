<?php

namespace App\Domain\Conversation\Stream;

/**
 * Stream do aplikace řemeslníka (#219): co se v jeho rozhovoru děje právě teď, dřív než to
 * aplikace dočte (`GET …/conversation/entries?after_seq=`), a že vznikl návrh mimo rozhovor (#615).
 * Zprávy jsou slovník `packages/contracts/events/conversation.json` ({@see StreamMessage}). Stream
 * nic neukládá a nic nezaručuje: co aplikace nestihla (výpadek, gateway neběží), dočte z rozhovoru
 * po kurzoru `seq` a návrhy mimo rozhovor obnovou výpisu návrhů; o výmazu ({@see StreamMessage::entriesErased()})
 * se dozví až s novým načtením rozhovoru.
 *
 * PHP nestreamuje samo (ADR 0034, 0042): zprávu předá gateway, která ji pošle otevřeným
 * spojením aplikací uživatele `$userId` ve firmě `$companyId`. Zákazníkovi nejde nikdy.
 */
interface ConversationStream
{
    /**
     * Předá zprávu aplikacím uživatele. Vrátí, jestli ji gateway převzala; selhání nikdy nevyhodí
     * (stream je jen zrychlení, ne zdroj pravdy).
     *
     * @param  array<string, mixed>  $message  zpráva podle {@see StreamMessage}
     */
    public function publish(string $companyId, string $userId, array $message): bool;
}
