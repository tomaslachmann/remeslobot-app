---
status: accepted
---

# Backend je modulární monolit v Laravelu s jedním vstupem pro zápis a vším v Postgresu

Backend je jedna Laravel aplikace (`apps/api`, ADR 0010) rozdělená na moduly v `app/Domain/<Modul>`: doménové akce, Hlídač, tah parťáka, kanály, návrhy, kalendář, doklady, šuplík, lidé. Modul smí jiný modul volat jen přes jeho rozhraní; architektonické testy to hlídají. Vedle ní běží jen Node gateway pro WebSockety a streamovaný přepis (ADR 0034). Mikroslužby ne: staví jeden člověk s agenty a hranice modulů vynucují testy, ne síť.

Každý zápis jde přes jedno rozhraní `Actions::run(Actor, Command): Result`. Akce jsou samostatné třídy (`IssueInvoice`, `ConfirmAppointment`…), ale pevné hranice, ověření podpisu zařízení u peněžních akcí, idempotence, transakce, krok do deníku a doménové události jsou jen v tomto vstupu. Nová akce, nový kanál ani nový AI nástroj je tak nemůže obejít. Zpřesňuje navržený ADR 0013.

Data, fronta úloh, transakční outbox doménových událostí a zámky jsou v PostgreSQL; Redis zatím ne. Každý řádek nese `company_id` a oddělení firem jistí kromě aplikačního filtru i row-level security (navržený ADR 0011, tímto přijatý). Výlohu a portál renderuje Laravel na serveru; živý chat výlohy jde přes Node gateway. Kontrakt mezi mobilem a API je OpenAPI generované z Laravelu a z něj TS klient v `packages/contracts`.

## Considered Options

- Mikroslužby po modulech: zamítnuto, provozní režie bez užitku pro jednoho vývojáře.
- Redis pro frontu a cache: odloženo, pro pilot s desítkou firem stačí Postgres a je to o jednu infrastrukturu míň.
- Samostatná frontendová aplikace pro výlohu a portál (Next.js): zamítnuto, další nasazovaná věc; realtime už drží gateway.
- Ruční tvar odpovědí API bez kontraktu: zamítnuto, agenti by tvar hádali.

## Consequences

- Nahrazuje navržený ADR 0012 (SPA, PWA a kontrakt) v části o kontraktu; PWA padla ve vizi.
- Přechod na Redis nebo samostatnou frontu je později možný bez změny modulů, outbox zůstává.
