<?php

/*
 * Stráže podnětů (ADR 0044): pojistka proti spuštění bez konce, ne pravidla, kdy se má parťák
 * ozvat. Jsou to konfigurace, ne dohody, a jdou změnit podle pilotu.
 * Strop 20 tahů na subjekt a den: rozhodnutí zakladatele 5. 11. 2026 („20 a 200 (Recommended)“, #223).
 * Dávky po 30 minutách: zadání #223.
 * Meze `revisit_at` (#1092, rozhodnutí orchestrátora 15. 11. 2026): čas od 5 minut do 90 dní od teď; kratší by tah
 * zacyklil a vyčerpal denní strop, vzdálenější by podnět nechal viset, protože se budí jen 24 hodin po `due_at`.
 */
return [
    'cues' => [
        'company_daily_turns' => (int) env('ASSISTANT_CUES_COMPANY_DAILY_TURNS', 200),
        'subject_daily_turns' => (int) env('ASSISTANT_CUES_SUBJECT_DAILY_TURNS', 20),
        'batch_minutes' => (int) env('ASSISTANT_CUES_BATCH_MINUTES', 30),
        // Jak dlouho se odkládá podnět z události, kterou způsobil vlastní krok Báry v tahu zákazníka, a podnět z karty,
        // ze které zákazníkovi neodešla odpověď (#1819): řemeslník má čas říct, co dál.
        // Tutéž dobu od rozhodnutí karty, úkonu v aplikaci nebo pokynu v rozhovoru platí podnět z něj v noci za reakci
        // na řemeslníka a nečeká na ráno (#2480, #2497, #2504).
        'customer_step_minutes' => (int) env('ASSISTANT_CUES_CUSTOMER_STEP_MINUTES', 60),
        // Myšlení po předané odpovědi zákazníka čeká na konec navazujícího tahu (#1218, rozhodnutí orchestrátora
        // 22. 11. 2026): stráž ho odkládá po minutě, a když navazující tah do stropu nevznikne ani neskončí, pustí ho.
        'follow_up_wait_minutes' => (int) env('ASSISTANT_CUES_FOLLOW_UP_WAIT_MINUTES', 10),
        // Odstup pokusů o kartu srážky po události srážky, když karta nevznikla (#352, část 4c).
        'collision_retry_minutes' => (int) env('ASSISTANT_CUES_COLLISION_RETRY_MINUTES', 30),
        // Nejkratší odstup pokusu od události srážky i mezi pokusy: první tah myšlení má doběhnout dřív.
        'collision_retry_min_minutes' => (int) env('ASSISTANT_CUES_COLLISION_RETRY_MIN_MINUTES', 5),
        // Rezerva závěrečné kontroly (oznámení řemeslníkovi) před lhůtou podržení srážky, které čeká na řemeslníka;
        // řemeslník po oznámení ještě stihne rozhodnout (review #1345, L3).
        'collision_notice_reserve_minutes' => (int) env('ASSISTANT_CUES_COLLISION_NOTICE_RESERVE_MINUTES', 120),
    ],
    // Denní strop karet Hlídače (#248, zakladatel 18. 11. 2026: „Denní strop karet, např. 5 (Recommended)“): drží ho
    // zakládání návrhu (`DailyCardCap`), ne stráž podnětů, proto mimo `cues`.
    'cards' => [
        'company_daily' => (int) env('ASSISTANT_CARDS_COMPANY_DAILY', 5),
    ],
    'revisit' => [
        'min_minutes' => (int) env('ASSISTANT_REVISIT_MIN_MINUTES', 5),
        'max_days' => (int) env('ASSISTANT_REVISIT_MAX_DAYS', 90),
    ],
    // Strop útraty tahu v mikro-USD (#1273, `TurnBudget`): smyčka ho hlídá před každým voláním modelu tahu. Výši po režimech
    // nenavrhujeme od stolu, vezme se z `assistant_turns.cost_microusd` po zkoušce fáze 2 („do té doby štědrá výchozí
    // hodnota“). Výchozích 0,50 USD je volba implementace, ne měření: běžný tah na Haiku stojí tisíciny USD, pojistka
    // 20 volání s kontextem 30 000 tokenů kolem 0,06 USD. Tahy řemeslníka a zákazníka běží od 5. 12. 2026 na Sonnetu
    // (zhruba desetkrát dráž: tah řemeslníka kolem 0,02 USD, pojistka 20 volání kolem 1,2 USD); strop jsme nezměnili,
    // vyšší tah ho dřív zastaví. `modes`: jméno režimu => vlastní strop, jinak výchozí.
    'turn_budget' => [
        'default_microusd' => (int) env('ASSISTANT_TURN_BUDGET_MICROUSD', 500_000),
        'modes' => [],
    ],
];
