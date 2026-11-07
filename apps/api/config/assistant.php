<?php

/*
 * Stráže podnětů (ADR 0044): pojistka proti spuštění bez konce, ne pravidla, kdy se má parťák
 * ozvat. Jsou to konfigurace, ne dohody, a jdou změnit podle pilotu.
 * Strop 20 tahů na subjekt a den: rozhodnutí zakladatele 5. 11. 2026 („20 a 200 (Recommended)“, #223).
 * Dávky po 30 minutách: zadání #223.
 */
return [
    'cues' => [
        'company_daily_turns' => (int) env('ASSISTANT_CUES_COMPANY_DAILY_TURNS', 200),
        'subject_daily_turns' => (int) env('ASSISTANT_CUES_SUBJECT_DAILY_TURNS', 20),
        'batch_minutes' => (int) env('ASSISTANT_CUES_BATCH_MINUTES', 30),
    ],
];
