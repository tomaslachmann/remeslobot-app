<?php

/*
 * Texty druhů přístupu (#1634) podle jména modulu v registru `AccessKinds`: `to` doplní výsledek vypnutí „Přístup … je vypnutý“,
 * `sees` řekne na kartě nabídky, co Bára s přístupem uvidí a co ne (spec #1, příběh 18), `forgotten` doplní výsledek
 * vypnutí o to, co se smazalo, jen u druhu se značkou `ForgetsData`. Nový druh = nový modul a jeho texty tady; že je
 * má každý registrovaný druh, hlídá `AccessToolsTest`. TODO(#746): změna textů pro model bez evalu.
 */
return [
    'kinds' => [
        'notifications' => [
            'to' => 'k oznámením',
            // Oznámení z telefonu nic nečtou, proto bez věty, co Bára neuvidí (zakladatel 27. 12. 2026).
            'sees' => 'Pošlu ti oznámení, když od tebe budu něco potřebovat nebo pro tebe budu mít zprávu. Bez oznámení to uvidíš, až otevřeš aplikaci.',
        ],
        'calendar' => [
            'to' => 'ke kalendáři',
            'forgotten' => ' a co z něj bylo načtené, je smazané',
            'sees' => 'Uvidím jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidím.',
        ],
        'contacts' => [
            'to' => 'ke kontaktům',
            // Ruční označení soukromých čísel zůstávají (zakladatel 20. 12. 2026: „Smazat jen otisky z telefonu“).
            'forgotten' => ' a otisky čísel z jeho kontaktů jsou smazané; co ti sám řekl o soukromých číslech, platí dál',
            'sees' => 'Poznám, když píše nebo volá někdo z tvých kontaktů. Jména ani čísla kontaktů si neukládám, jen jejich otisky.',
        ],
        'call_forwarding' => [
            'to' => 'k přesměrování hovorů',
            // TODO(#45): až Bára hovory přebírá, „Hovory, které nezvedneš, převezmu.“
            'sees' => 'Hovory zatím přebírat neumím. Až to půjde, převezmu jen ty, které nezvedneš; tvoje ostatní hovory ani zprávy neuvidím.',
        ],
    ],
];
