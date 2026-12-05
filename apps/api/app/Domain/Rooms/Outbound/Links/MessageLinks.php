<?php

namespace App\Domain\Rooms\Outbound\Links;

use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Registry\NamedRegistry;

/**
 * Odkazy v odchozích zprávách (#277): registr modulů {@see MessageLink} a jediné místo, kde se zástupné místo odkazu
 * nahradí adresou. Rozvíjí se jen podle odkazu, který zpráva nese v řádku (`link_kind`, `link_ref`), nikdy hledáním
 * v textu: zpráva bez odkazu zůstane, jak je, i když zástupné místo napíše model nebo zákazník. Odkaz nese jen šablona
 * z kódu ({@see MessageTemplates::renderLinked()}), takže zástupné místo v jejím
 * textu je právě jedno. Volají ho jen odeslání kanálem (`Addressee`) a výloha zákazníka (`StorefrontReplies`);
 * rozvinutý text se nikam neukládá. Podle druhu odkazu se nevětví.
 *
 * @extends NamedRegistry<MessageLink>
 */
final class MessageLinks extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Odkaz ve zprávě';
    }

    protected function type(): string
    {
        return MessageLink::class;
    }

    /**
     * Text zprávy `$message`, jak ho dostane zákazník: s adresou odkazu místo zástupného místa; zpráva bez odkazu
     * beze změny. Čte ve firmě z kontextu volajícího.
     *
     * @throws UnavailableLink adresu nejde složit: modul ji nedá (mrtvý nebo cizí odkaz), neznámý druh odkazu, nebo
     *                         text nemá zástupné místo právě jednou (chyba šablony); zpráva s ním neodejde
     */
    public function expand(RoomMessage $message): string
    {
        if ($message->link_kind === null || $message->link_ref === null) {
            return $message->body;
        }
        $link = $this->find($message->link_kind) ?? throw new UnavailableLink("Zpráva {$message->id} nese neznámý druh odkazu {$message->link_kind}.");
        $parts = explode($link->placeholder(), $message->body);
        if (count($parts) !== 2) {
            throw new UnavailableLink("Zpráva {$message->id} s odkazem {$message->link_kind} nemá zástupné místo právě jednou.");
        }
        $url = $link->url($message) ?? throw new UnavailableLink("Odkaz {$message->link_kind} zprávy {$message->id} nejde složit: neplatí, nepatří příjemci, nebo ho nesloží platný klíč.");

        return $parts[0].$url.$parts[1];
    }
}
