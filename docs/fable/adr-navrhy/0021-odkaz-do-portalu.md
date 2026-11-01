---
status: proposed
---

# Odkaz do portálu je náhodný token vázaný na zakázku a kontaktní osobu

Realizace ADR 0005. `PortalLink` je 32 bajtů náhody v URL (`/p/<token>`), v DB jen jeho SHA-256 hash. Odkaz patří jedné zakázce a jednomu příjemci (zákazník nebo kontaktní osoba) a otevírá jen doklady, nabídky, protokoly a zprávy této zakázky. Platí, dokud ho řemeslník nezneplatní nebo zakázka neskončí (+ 90 dní). Otevření vymění token za krátkou portálovou session v samostatné cookie, oddělené od session uživatele firmy (starý systém je sdílel).

Citlivé akce (schválení revize nabídky, podpis protokolu) navíc potvrdí 6místný jednorázový kód poslaný na e-mail nebo telefon příjemce. Schválení uloží revizi, jméno, čas, IP a user-agent. Notifikace „zákazník otevřel“ je událost zakázky.

## Considered Options

- Podepsané URL Laravelu (`temporarySignedRoute`): zamítnuto, nejdou zneplatnit jednotlivě a mají pevnou expiraci.
- Odkaz na zákazníka napříč zakázkami: zamítnuto pro MVP, u SVJ by kontaktní osoba viděla zakázky jiných kontaktních osob.

## Consequences

- Portálové endpointy používají vlastní `Actor::portal(link)` a stejné doménové akce jako aplikace.
- Rate limit na `/p/*` a na ověřovací kód.
