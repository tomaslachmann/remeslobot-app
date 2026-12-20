<?php

/*
 * Texty druhů přístupu (#1634) podle jména modulu v registru `AccessKinds`: `to` doplní výsledek vypnutí „Přístup … je vypnutý“,
 * `sees` řekne na kartě nabídky, co Bára s přístupem uvidí a co ne (spec #1, příběh 18). Nový druh = nový modul
 * a jeho texty tady; že je má každý registrovaný druh, hlídá `AccessToolsTest`.
 */
return [
    'kinds' => [
        'notifications' => [
            'to' => 'k oznámením',
            'sees' => 'Bára ti tak pošle upozornění do telefonu. Z telefonu nic nevidí.',
        ],
        'calendar' => [
            'to' => 'ke kalendáři',
            'sees' => 'Bára uvidí jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidí.',
        ],
        'contacts' => [
            'to' => 'ke kontaktům',
            'sees' => 'Bára pozná, když píše nebo volá někdo z tvých kontaktů. Jména ani čísla kontaktů si neukládá, jen jejich otisky.',
        ],
        'call_forwarding' => [
            'to' => 'k přesměrování hovorů',
            // TODO(#45): až Bára hovory přebírá, „Hovory, které nezvedneš, převezme Bára.“
            'sees' => 'Bára zatím hovory přebírat neumí. Až to půjde, převezme jen ty, které nezvedneš; tvoje ostatní hovory ani zprávy neuvidí.',
        ],
    ],
];
