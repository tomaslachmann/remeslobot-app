<?php

// Texty stránky termínu v portálu (#35), dotazu k nabídce a jejího přijetí s kódem z SMS (#274). Karta podle stavu termínu, skončený termín podle stavu a důvodu
// konce (`<stav>_<důvod>`), když pro důvod vlastní text je. `:when` je čas termínu, `:deadline` jeho lhůta.
// Odmítnutí kroku podle kódu odmítnutí akce: zákazník nikdy nevidí důvod psaný pro parťáka nebo řemeslníka
// a nedozví se nic o jiných termínech řemeslníka.
return [
    'appointment' => [
        'awaiting_tradesman' => [
            'title' => 'Čeká na potvrzení',
            'text' => 'Termín :when čeká, až ho řemeslník potvrdí. Odpověď budete mít nejpozději :deadline.',
            'cancel' => 'Stáhnout žádost',
        ],
        'awaiting_customer' => [
            'title' => 'Navržený termín',
            'text' => 'Řemeslník navrhuje :when. Potvrďte ho prosím, nebo vyberte jiný čas.',
        ],
        'agreed' => [
            'title' => 'Potvrzeno',
            'text' => 'Termín :when je domluvený.',
            'cancel' => 'Zrušit termín',
        ],
        'released' => [
            'title' => 'Termín se uvolnil',
            'text' => 'Termín :when nevyšel. Omlouváme se. Vyberte prosím jiný čas.',
        ],
        'released_withdrawn' => [
            'title' => 'Žádost stažena',
            'text' => 'Žádost o termín :when jste stáhli. Když budete chtít, vyberte jiný čas.',
        ],
        'cancelled' => [
            'title' => 'Zrušeno',
            'text' => 'Termín :when je zrušený.',
        ],
    ],
    'quote' => [
        'title' => 'Nabídka',
        'total' => 'Celkem k úhradě :amount',
        'no_total' => 'Cenu vám potvrdí řemeslník.',
        'valid_until' => 'Platí do :date.',
        'state' => [
            'accepted' => 'Nabídku jste přijali.',
            'lapsed' => 'Platnost nabídky uplynula. Napište prosím řemeslníkovi, pošle vám novou.',
            'closed' => 'Nabídka už neplatí.',
        ],
        'accept' => [
            'send' => 'Přijímám',
            'hint' => 'Přijetí potvrdíte kódem, který vám pošleme v SMS.',
            'code_sent' => 'Poslali jsme vám SMS s kódem. Opište ho sem a přijetí potvrďte.',
            'code' => 'Kód z SMS',
            'confirm' => 'Potvrzuji přijetí',
            'resend' => 'Poslat nový kód',
        ],
        'question' => [
            'title' => 'Máte k nabídce dotaz?',
            'label' => 'Napište, na co se chcete zeptat',
            'send' => 'Mám dotaz',
        ],
    ],
    'rejection' => [
        'default' => 'Tenhle krok se nepodařil. Zkuste to prosím znovu, nebo napište řemeslníkovi.',
        'conflict' => 'Termín se mezitím změnil. Podívejte se prosím, jak vypadá teď.',
        'transition_not_allowed' => 'Termín se mezitím změnil. Podívejte se prosím, jak vypadá teď.',
        'reschedule_pending' => 'Přesun tohoto termínu už čeká na řemeslníka.',
        'original_cancelled' => 'Původní termín mezitím zrušili, přesun s ním skončil.',
        'live_appointment' => 'K zakázce už je jiný termín. Podívejte se prosím, jak vypadá teď.',
        'time_not_free' => 'Ten čas už není volný. Vyberte prosím jiný.',
        'time_taken' => 'Ten čas už není volný. Vyberte prosím jiný.',
        'collides_with_hold' => 'Ten čas už není volný. Vyberte prosím jiný.',
        'collides_with_pending' => 'Ten čas už není volný. Vyberte prosím jiný.',
        'before_hold_deadline' => 'Ten čas už nejde nabídnout. Vyberte prosím jiný.',
        'invalid_times' => 'Vybraný čas se nepodařilo přečíst. Vyberte ho prosím znovu.',
        'stale_page' => 'Stránka je zastaralá. Zkuste to prosím znovu.',
        'job_closed' => 'Zakázka už je uzavřená. Napište prosím řemeslníkovi.',
        'invalid_text' => 'Dotaz se nepodařilo přečíst. Zkraťte ho prosím, nebo ho napište znovu.',
        'quote_changed' => 'Nabídka se mezitím změnila. Podívejte se prosím na novou verzi.',
        'quote_not_awaiting_acceptance' => 'Nabídku už nejde přijmout. Napište prosím řemeslníkovi.',
        'question_not_received' => 'Dotaz se nepodařilo odeslat. Napište prosím řemeslníkovi.',
        'acceptance_code_missing' => 'K tomuto formuláři kód neplatí. Nechte si prosím poslat nový.',
        'acceptance_code_wrong' => 'Kód nesouhlasí. Zkontrolujte ho prosím a zadejte znovu.',
        'acceptance_code_expired' => 'Platnost kódu vypršela. Nechte si prosím poslat nový.',
        'acceptance_code_exhausted' => 'Kód jste zadali špatně příliš mnohokrát. Nechte si prosím poslat nový.',
        'acceptance_code_too_soon' => 'Kód jsme poslali před chvílí. Nový půjde poslat za minutu.',
        'acceptance_code_limit' => 'Za poslední hodinu odešlo kódů moc. Zkuste to prosím později, nebo napište řemeslníkovi.',
        'acceptance_code_phone_limit' => 'Na vaše číslo dnes odešlo kódů moc. Zkuste to prosím zítra, nebo napište řemeslníkovi.',
        'acceptance_code_unavailable' => 'Kód teď nejde poslat. Zkuste to prosím později, nebo napište řemeslníkovi.',
    ],
];
