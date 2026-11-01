---
status: proposed
supersedes: 0017
---

# Přihlášení v MVP jen jednorázovým kódem e-mailem; Google a Apple společně až po MVP

Uživatel zadá e-mail a opíše 6místný kód, který mu přijde e-mailem (platnost 10 minut, 5 pokusů, hash v DB); heslo je volitelné a nastavuje se až v profilu. Jiná přihlašovací služba v MVP není. V nativní aplikaci je session Sanctum token uložený v `expo-secure-store`; na webu (portál, předplatné) Sanctum cookie. Stejný mechanismus kódu slouží ověření citlivých akcí v portálu (ADR 0021).

Důvod změny proti ADR 0017: App Store guideline 4.8 (ověřené znění 30. 10. 2026) vyžaduje u aplikace, která používá přihlášení třetí stranou pro primární účet, rovnocennou volbu s omezeným sběrem dat a skrytím e-mailu, tedy prakticky Sign in with Apple. Výjimka platí, pokud „Your app exclusively uses your company's own account setup and sign-in systems.“ Ponechat Google by tedy vynutilo Apple (Services ID, relay adresy, které komplikují pozvánky členů podle e-mailu). Kód e-mailem je vlastní systém, funguje stejně na iOS, Androidu i webu a onboarding nezdržuje.

Google a Sign in with Apple se přidají **společně** po MVP, pokud se ukáže poptávka; do té doby se neimplementuje ani jedno.

## Considered Options

- Google + kód (ADR 0017): zamítnuto kvůli 4.8 v nativní aplikaci.
- Google + Apple hned: dvě integrace navíc, Apple Services ID a relay adresy v MVP; odloženo.
- Magic link (Q33): zamítnuto už v ADR 0017; v nativní aplikaci by šel přes universal link, ale kód funguje všude a sdílí mechanismus s portálem.
- Passkeys: dobrý kandidát hned po MVP; obnova účtu stejně potřebuje e-mailový kód.

## Consequences

- Mění Q33 a přijaté N2 (přihlášení kódem zůstává, Google v MVP padá).
- E-mail musí dorazit do 30 s: SES eu-central-1 s vlastní doménou a DKIM od fáze 0.
- Autofill kódu z Mailu na iOS není ověřený; UI kód přijme i vložením ze schránky.
- Portál a veřejný profil se 4.8 netýkají (web).
