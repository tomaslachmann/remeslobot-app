<?php

// Texty stránky termínu v portálu (#35), dotazu k nabídce a jejího přijetí (#274) a odmítnutí (#1542), vystaveného dokladu (#278), podepsaného předávacího protokolu (#1579; odkaz na PDF a „připravuje se“ sdílí s dokladem; odkaz na PDF nabídky #2009 je totéž `portal.document.pdf`, „připravuje se“ u nabídky není). Karta podle stavu termínu, skončený termín podle stavu a důvodu
// konce (`<stav>_<důvod>`), když pro důvod vlastní text je; termín, který zákazník do lhůty nepotvrdil, má `<stav>_unconfirmed` (čekající po lhůtě ji už nejmenuje, #231). `:when` je čas termínu, `:deadline` jeho lhůta.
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
            'text' => 'Řemeslník navrhuje :when. Potvrďte ho prosím nejpozději :deadline, nebo vyberte jiný čas.',
        ],
        'awaiting_customer_unconfirmed' => [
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
        'released_unconfirmed' => [
            'title' => 'Termín se uvolnil',
            'text' => 'Termín :when jsme uvolnili, protože jsme včas nedostali vaše potvrzení. Vyberte prosím jiný čas.',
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
            'declined' => 'Nabídka je odmítnutá. Napište prosím řemeslníkovi, když budete chtít novou.',
            'closed' => 'Nabídka už neplatí.',
            'updating' => 'Řemeslník nabídku upravuje, přijmout půjde až nová. Když spěcháte, napište mu níže.',
        ],
        'accept' => [
            'send' => 'Přijímám',
        ],
        'decline' => [
            'open' => 'Odmítám',
            'question' => 'Opravdu chcete nabídku odmítnout? Řemeslník se to dozví.',
            'reason' => 'Proč nabídku odmítáte? (nepovinné)',
            'send' => 'Ano, odmítám nabídku',
        ],
        'question' => [
            'title' => 'Máte k nabídce dotaz?',
            'label' => 'Napište, na co se chcete zeptat',
            'send' => 'Mám dotaz',
        ],
    ],
    'document' => [
        'number' => 'Číslo :number',
        'amount' => ':label :amount',
        'due' => 'Splatnost :date',
        'state' => [
            'payable' => 'Zbývá zaplatit :amount.',
            'overdue' => 'Po splatnosti. Zbývá zaplatit :amount.',
            'payable_partly' => 'Zaplaceno :paid, zbývá zaplatit :amount.',
            'overdue_partly' => 'Po splatnosti. Zaplaceno :paid, zbývá zaplatit :amount.',
            'paid' => 'Uhrazeno. Děkujeme.',
            'settled' => 'Nic nezbývá zaplatit.',
        ],
        'qr' => 'QR platba',
        'account' => 'Účet :account, variabilní symbol :symbol',
        'pdf' => 'Stáhnout PDF',
        'pdf_pending' => 'PDF se připravuje. Zkuste to prosím za chvíli.',
    ],
    'handover' => [
        'title' => 'Předávací protokol',
        'signed' => 'Podepsáno :date.',
        'reservations' => 'Výhrady: :text',
    ],
    'papers' => [
        'title' => 'Dokumenty',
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
        'quote_newer_version_waiting' => 'Tuhle nabídku už přijmout nejde, řemeslník ji upravuje a přijmout půjde až nová. Když spěcháte, napište mu níže.',
        'quote_not_awaiting_acceptance' => 'Na nabídku už nejde odpovědět. Napište prosím řemeslníkovi.',
        'invalid_reason' => 'Důvod se nepodařilo přečíst. Zkraťte ho prosím, nebo ho napište znovu.',
        'quote_decline_reason_too_long' => 'Důvod je moc dlouhý. Zkraťte ho prosím.',
        'quote_withdrawn' => 'Nabídka už neplatí, řemeslník ji stáhl. Napište mu prosím.',
        'question_not_received' => 'Dotaz se nepodařilo odeslat. Napište prosím řemeslníkovi.',
    ],
];
