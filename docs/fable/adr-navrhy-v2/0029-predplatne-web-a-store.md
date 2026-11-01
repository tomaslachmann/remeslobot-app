---
status: proposed
---

# Předplatné jde koupit na webu přes Stripe i v aplikaci přes IAP a Play Billing; stav práv je jen na serveru

Jedna cena za firmu, AI v ceně, členové zdarma, roční platba se dvěma měsíci zdarma (Q18) zůstává. Předplatné se dá koupit **na webu přes Stripe Billing (Cashier)** i **v aplikaci přes In-App Purchase (StoreKit 2) a Google Play Billing za stejnou cenu**. Server sjednotí všechny zdroje do `Subscription(source: stripe|apple|google, external_id, renews_at, status)` z webhooků (Stripe, App Store Server Notifications, Play Developer Notifications) a je jediným zdrojem pravdy o právech firmy; aplikace se nikdy nerozhoduje podle lokálního stavu účtenky. Zkušební období 14 dní bez karty je serverové, během něj se nic nekupuje. Po trialu aplikace ukáže kartu „Předplatit“ s nákupem v aplikaci a s odkazem na web.

Důvod: App Store guideline 3.1.1 vyžaduje IAP pro odemykání funkcí včetně předplatného; 3.1.3(b) dovoluje přístup k předplatnému koupenému jinde jen tehdy, „provided those items are also available as in-app purchases within the app“; výjimka 3.1.3(c) pro enterprise výslovně říká, že prodeje jednotlivcům musí jít přes IAP, takže OSVČ pod ni nespadá (znění ověřeno 30. 10. 2026). V EU od 1. 10. 2026 (Attachment 14 DPLA): provize za IAP 26 %, **15 % v Small Business Programu** a u předplatných po prvním roce; odkaz na nákup mimo aplikaci je povolen se „store services commission“ 15 %/10 % z prodejů do 7 dnů od klepnutí. Google Play v EHP: 10 % + 5 % poplatek za billing do 1 mil. USD (neověřeno v primárním zdroji).

Zda IAP a Play Billing integrovat přímo (ověřování přes App Store Server API a Play Developer API), nebo přes RevenueCat (méně kódu, sjednocené webhooky, zpracovatel v USA s minimem dat), je otevřené rozhodnutí R3; doporučení pro jednoho vývojáře je RevenueCat po ověření ceníku a DPA.

## Considered Options

- Jen Stripe na webu a aplikace bez nákupu: zamítnuto, riziko zamítnutí podle 3.1.1/3.1.3(b) a právní výklady místo produktu.
- Jen IAP/Play: zamítnuto, provize 15 % z každé firmy a žádná cesta pro kancelář na webu.
- Trial „do první zaplacené faktury“ (otevřený návrh): odloženo po MVP jako experiment; s IAP a Q18 je 14 dní jednodušší.

## Consequences

- Mění Q18 v části kanálů nákupu; cena zůstává (~299 Kč/měs., doladit).
- Daňové doklady za předplatné: Stripe Invoicing pro web; u store prodejů je prodejcem Apple/Google (řeší O4 z `navrh.md` jen pro web).
- Režim jen pro čtení po konci trialu (Q41) a S6 se nemění.
- Zpracovatelé navíc: Apple, Google, případně RevenueCat; do podmínek a seznamu v aplikaci.
