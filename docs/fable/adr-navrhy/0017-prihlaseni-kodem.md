---
status: accepted
date: 2026-10-30
---

# Přihlášení: Google a jednorázový kód e-mailem, Apple až s nativní aplikací

Uživatel se přihlásí přes Google (Socialite), nebo zadá e-mail a opíše 6místný kód, který mu přijde e-mailem (platnost 10 minut, 5 pokusů, hash v DB). Kód nahrazuje magic link. Heslo je volitelné: kdo chce, nastaví si ho v profilu, ale onboarding ho nevyžaduje. Session je Sanctum SPA cookie (HttpOnly, SameSite=Lax) na stejném originu jako API. Tokeny v `localStorage` (starý systém) ne.

Důvod pro kód místo odkazu: na iOS má webová aplikace přidaná na plochu oddělené úložiště od Safari (WebKit bug 181849; WebKit ji popisuje jako „not part of Safari“). Odkaz z Mailu se otevře v Safari a session vznikne tam, ne v nainstalované PWA. Opsání kódu funguje v jakémkoli kontextu. Stejný mechanismus slouží i k ověření citlivých akcí v portálu (ADR 0021).

Sign in with Apple odkládám. Pravidlo App Store 4.8 se týká nativních aplikací, ne webu. Pro web je potřeba placený Apple Developer Program, Services ID a Socialite ho nemá vestavěný (balíček `socialiteproviders/apple`). Navíc skrytá relay adresa Apple komplikuje párování pozvánek členů podle e-mailu. Smysl dostane s nativní iOS aplikací.

## Considered Options

- Magic link (Q33): zamítnuto kvůli iOS PWA výše.
- Povinné heslo: zamítnuto, zdržuje onboarding (cíl < 5 min) a přidává reset hesla jako útočnou plochu.
- Passkeys (WebAuthn): dobrý kandidát hned po MVP; v MVP ne, protože obnova účtu stejně potřebuje e-mailový kód.

## Consequences

- Mění Q33: magic link pro uživatele a Apple v MVP odpadají.
- E-mail musí dorazit do 30 s; transakční odesílání přes EU poskytovatele s vlastní doménou a DKIM od fáze 0.
