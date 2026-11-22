<?php

// Texty stránky termínu v portálu podle stavu termínu (#35). `:when` je čas termínu, `:deadline` jeho lhůta.
return [
    'appointment' => [
        'awaiting_tradesman' => [
            'title' => 'Čeká na potvrzení',
            'text' => 'Termín :when čeká, až ho řemeslník potvrdí. Odpověď budete mít nejpozději :deadline.',
        ],
        'awaiting_customer' => [
            'title' => 'Navržený termín',
            'text' => 'Řemeslník navrhuje :when. Potvrďte ho prosím, nebo vyberte jiný čas.',
        ],
        'agreed' => [
            'title' => 'Potvrzeno',
            'text' => 'Termín :when je domluvený.',
        ],
        'released' => [
            'title' => 'Termín se uvolnil',
            'text' => 'Termín :when nevyšel. Omlouváme se. Vyberte prosím jiný čas.',
        ],
        'cancelled' => [
            'title' => 'Zrušeno',
            'text' => 'Termín :when je zrušený.',
        ],
    ],
];
