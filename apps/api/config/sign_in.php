<?php

/*
 * Přihlášení (#13). Rozhodnutí zakladatele jsou v #13:
 * https://github.com/tomaslachmann/remeslobot-app/issues/13#issuecomment-6599391295 (kód, nonce,
 * token, zámek), #issuecomment-6599330454 (regiony, odhlášení, název firmy) a
 * #issuecomment-6599275737 (retence, globální strop). Hodnoty bez odkazu jsou „moje rozhodnutí
 * (implementace)“. Všechny jdou změnit proměnnou prostředí.
 */
return [
    'code' => [
        // Rozhodnutí zakladatele (#13): 6 číslic, platí 10 min, nový kód nejdřív po 60 s.
        'digits' => (int) env('SIGN_IN_CODE_DIGITS', 6),
        'valid_seconds' => (int) env('SIGN_IN_CODE_VALID_SECONDS', 600),
        'resend_seconds' => (int) env('SIGN_IN_CODE_RESEND_SECONDS', 60),
        // Rozhodnutí orchestrátora (#210): správné opsání, po kterém ještě něco chybí, platnost obnoví; od odeslání
        // ale kód nikdy neplatí déle než 30 minut.
        'max_seconds' => (int) env('SIGN_IN_CODE_MAX_SECONDS', 1800),
    ],

    'lock' => [
        // Zadání #13 a rozhodnutí zakladatele: 5 špatných kódů zamkne číslo pro danou IP adresu
        // (a pro dané zařízení) na 15 minut.
        'attempts' => (int) env('SIGN_IN_LOCK_ATTEMPTS', 5),
        'seconds' => (int) env('SIGN_IN_LOCK_SECONDS', 900),
        // Moje rozhodnutí (implementace): špatné kódy pro adresu a zařízení se počítají v okně
        // 15 min, takže starý překlep se nepočítá ještě druhý den.
        'window_seconds' => (int) env('SIGN_IN_LOCK_WINDOW_SECONDS', 900),
        // Rozhodnutí zakladatele (#13): pojistka na číslo ze všech adres dohromady, 20 za hodinu.
        // Zámek počítání nevynuluje: další špatný kód v téže hodině číslo zamkne znovu.
        'phone_attempts' => (int) env('SIGN_IN_PHONE_LOCK_ATTEMPTS', 20),
        'phone_window_seconds' => (int) env('SIGN_IN_PHONE_LOCK_WINDOW_SECONDS', 3600),
    ],

    // Rozhodnutí zakladatele (#13): kód jen na mobilní čísla z CZ a SK.
    'sms_regions' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGN_IN_SMS_REGIONS', 'CZ,SK'))))),

    'limits' => [
        // Moje rozhodnutí (implementace): nejvýš 5 kódů na jedno číslo nebo jeden e-mail (#210) za 24 hodin.
        'codes_per_phone_per_day' => (int) env('SIGN_IN_CODES_PER_PHONE_PER_DAY', 5),
        // Moje rozhodnutí (implementace): nejvýš 10 žádostí o kód z jedné adresy (IPv6 /64) za hodinu.
        'codes_per_ip_per_hour' => (int) env('SIGN_IN_CODES_PER_IP_PER_HOUR', 10),
        // Rozhodnutí zakladatele (#13): jeden globální strop odeslaných SMS za den pro celou
        // platformu; při vyčerpání dostane upozornění jen provozovatel. Výše (2000) je moje rozhodnutí.
        'codes_per_day' => (int) env('SIGN_IN_CODES_PER_DAY', 2000),
        // Globální strop odeslaných e-mailů s kódem za den (#210), počítá se zvlášť od SMS. Výše je moje rozhodnutí.
        'email_codes_per_day' => (int) env('SIGN_IN_EMAIL_CODES_PER_DAY', 2000),
        // Moje rozhodnutí (implementace): nejvýš 20 pokusů o přihlášení z jedné adresy za minutu.
        'attempts_per_ip_per_minute' => (int) env('SIGN_IN_ATTEMPTS_PER_IP_PER_MINUTE', 20),
    ],

    // Povinný doklad o ověřeném e-mailu při registraci s povinným e-mailem (#210). Zakladatel 22. 12. 2026: „Postavit
    // hned, zapnout s #490“, protože dřív e-mail s kódem neodejde. TODO(#490): zapnout se skutečným odesíláním.
    'email_proof_required' => (bool) env('SIGN_IN_EMAIL_PROOF_REQUIRED', false),

    // Rozhodnutí zakladatele (#13): nonce pro Apple a Google platí 10 min; stejně platí doklad o ověřeném e-mailu (#210).
    'nonce_seconds' => (int) env('SIGN_IN_NONCE_SECONDS', 600),

    'token' => [
        // Rozhodnutí zakladatele (#13): token vyprší po 90 dnech nečinnosti, použití ho prodlouží.
        'idle_days' => (int) env('SIGN_IN_TOKEN_IDLE_DAYS', 90),
        // Moje rozhodnutí (implementace): čas použití se zapíše nejvýš jednou za hodinu.
        'touch_seconds' => (int) env('SIGN_IN_TOKEN_TOUCH_SECONDS', 3600),
    ],

    // Rozhodnutí zakladatele (#13): kódy, zámky a nonce se mažou 24 h po poslední změně.
    'retention_hours' => (int) env('SIGN_IN_RETENTION_HOURS', 24),

    'company' => [
        // Zástupný název a předpona slugu firmy do hotového onboardingu (#75), který název dodá
        // (rozhodnutí manažera v #13).
        'placeholder_name' => (string) env('SIGN_IN_COMPANY_PLACEHOLDER_NAME', 'Moje firma'),
        'slug_prefix' => (string) env('SIGN_IN_COMPANY_SLUG_PREFIX', 'firma-'),
    ],
];
