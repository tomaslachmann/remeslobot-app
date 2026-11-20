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
        // Jak dlouho se odkládá podnět z události, kterou způsobil vlastní krok Báry v tahu zákazníka.
        'customer_step_minutes' => (int) env('ASSISTANT_CUES_CUSTOMER_STEP_MINUTES', 60),
    ],
    'revisit' => [
        'min_minutes' => (int) env('ASSISTANT_REVISIT_MIN_MINUTES', 5),
        'max_days' => (int) env('ASSISTANT_REVISIT_MAX_DAYS', 90),
    ],
];
