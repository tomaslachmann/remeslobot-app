---
status: accepted, upřesněno ADR 0041 a 0043
---

# Aktuální stav v tabulkách, jeden neměnný log událostí, malé agregáty a explicitní souběh

Aktuální stav žije v běžných tabulkách. Vedle nich je **jeden append-only log doménových událostí** celé firmy (`domain_events`), který je zároveň transakčním outboxem (ADR 0035): událost vzniká ve stejné transakci jako změna stavu a konzumenti (Hlídač, push, projekce) čtou s vlastním kurzorem. Příběh dokladu, časová osa zakázky, detail dne i stopa v rozhovoru jsou dotazy nad tímto logem. Samostatné tabulky historie (`job_events` z ADR 0014) nevznikají. Plný event sourcing ne: ověření reality v Hlídači potřebuje dotazy nad aktuálním stavem a GDPR výmaz by v něm byl drahý (ADR 0040).

**Návrh** a **krok** nejsou pohledy nad logem, ale vlastní agregáty s životním cyklem (čeká, rozhodnuto, vráceno). Vedle nich `action_invocations` zaznamená každý příkaz poslaný do `Actions::run`, i odmítnutý pevnou hranicí; právě to je „zahodil“ v deníku.

Pravidla pro data:
- **Agregát = jedna transakce.** Zakázka; nabídka s verzemi; doklad s položkami; platba s alokacemi; člověk; termín; zpráva v místnosti; pravidlo s verzemi; návrh; krok. Jedna transakce mění jeden agregát a zapíše událost. Jediná povolená výjimka: přepočet stavu zakázky (ADR 0014) je synchronní projektor v téže transakci.
- **Souběh:** agregáty nesou `version` a příkaz nese očekávanou verzi. Rozhodnutí o návrhu je `UPDATE … WHERE status = 'pending'`: první vyhrává, druhý dostane „už vyřízeno“. Schválení je vázané na hash obsahu návrhu, který podepisuje i biometrický klíč zařízení. Konflikt verze (typicky dvě zařízení) dostane „zastaralé“, nikdy „poslední vyhrává“.
- **Idempotence:** každý pokus o příkaz je vlastní řádek; klíč je unikátní ve firmě jen pro rozpracovaný nebo konečný výsledek (`pending`, `ok`, `conflict`, částečný index), takže odmítnutí pevnou hranicí nebo podpisem zůstane v historii a stejný příkaz jde po nápravě poslat se stejným klíčem znovu; klíč nejde použít pro jiný příkaz; příchozí zprávy UNIQUE `(provider, provider_message_id)`; odchozí zprávy mají stavy `queued → dispatching → sent` s dohledáním u poskytovatele, SMS se nikdy neposílá znovu naslepo; Hlídač UNIQUE `(rule_version_id, trigger_key)`.
- **Vrácení** odchozí zprávy je zpožděné odeslání (`dispatch_after`, stav `queued`). Po odeslání už jen kompenzační příkaz, nikdy mazání. Okno na vrácení mají jen mail a SMS; výloha a hovor ho nemají (upřesněno ADR 0041).
- **Žádný obecný soft delete.** Explicitní stavy (zrušeno, ukončeno, nahrazeno); skutečně se maže jen koncept a výmaz osobních údajů.
- **Identity** jsou UUIDv7 a může je vygenerovat i telefon (idempotence požadavku, ADR 0043). Sloučení dvou lidí nechá přesměrování starého ID na nové.
- **Čas:** `timestamptz` a IANA časové pásmo firmy; „den“ (`local_date`) se ukládá explicitně při zápisu, protože `AT TIME ZONE` nejde do generovaného sloupce. Data plnění a splatnosti jsou `date`. České svátky jsou data. Termíny jsou `tstzrange` s `EXCLUDE` proti překryvu u jednoho pracovníka.
- **Oddělení firem (upřesňuje ADR 0011):** RLS kontext se nastavuje `set_config('app.company_id', …, true)`, tedy jen pro transakci, ne pro spojení. Politiky mají i `WITH CHECK`. Cizí klíče v rámci firmy jsou složené `(company_id, id)`, takže odkaz na záznam jiné firmy databáze odmítne. Směrování příchozí zprávy na firmu (číslo, e-mailová adresa) je jediná úzká funkce `SECURITY DEFINER`.

Log událostí má pevné pořadí čtení: `bigserial` se commituje mimo pořadí, proto konzumenti čtou jen události pod hranicí nejstarší rozpracované transakce (`pg_snapshot_xmin`), aby žádnou nepřeskočili. Aplikační role nemá na `domain_events` UPDATE ani DELETE.

## Consequences

- Nahrazuje navržené ADR 0022 (karta jako jediný zápis AI); jeho roli přebírají návrh a krok (CONTEXT.md) a odesílání podle ADR 0033.
- ADR 0014 platí s tím, že časová osa zakázky je filtr logu, ne `job_events`.
- Test izolace firem v CI pokrývá i složené cizí klíče a transakční RLS v dlouho běžícím workeru.
- Offline fronta není (ADR 0043); idempotence a verze agregátů zůstávají.
