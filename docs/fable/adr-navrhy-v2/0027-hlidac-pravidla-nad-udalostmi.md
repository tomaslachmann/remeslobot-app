---
status: superseded by ADR 0032
---

# Hlídač: proaktivní karty vznikají z deterministických pravidel nad událostmi zakázky, LLM píše jen texty

**Hlídač** (`Watcher`) je sada pravidel (`WatcherRule` třídy s rozhraním `applies(CompanySnapshot): iterable<CardCandidate>`), které běží jako posluchač doménových událostí po commitu a jednou za hodinu ze scheduleru. Pravidlo vytvoří **Kartu** (ADR 0022) se `source: rule`, kódem pravidla a `trigger_event_id`; unikát `(company_id, rule_code, trigger_event_id)` zaručí idempotenci. Pravidla nerozhodují modelem: spouštěč, lhůta, příjemce i akce jsou kód s tabulkovým testem jako `JobStatusPolicy`. LLM se volá jen pro text zprávy (připomínka nabídky, upomínka, odpověď zákazníkovi) **bez nástrojů a bez dat jiných zákazníků**, a text je vždy koncept, který odešle člověk.

Pravidla v MVP: faktura z dokončení (`handover_signed` bez dokladu), záloha po schválení, nabídka bez odpovědi (otevřená 3 dny / neotevřená 5 dní), po splatnosti (3. a 14. den), zítra termín, poptávka bez rozhodnutí 24 h, ranní „Dnes“, týdenní zrcadlo. Lhůty jsou parametry per firma a jejich výchozí hodnoty určí Wizard of Oz (spike S4).

Pravidla ticha jsou součást produktu: push jen ranní souhrn plus čtyři okamžité události (poptávka, zpráva zákazníka, schválení, podpis); denní strop 5 karet (OSVČ) / 8 (firma), přebytek se přesune podle priority (termín → peníze → prodej → pořádek); cooldown 3 dny na dvojici (zakázka, pravidlo), nejvýš dvakrát; žádné karty mimo pracovní dobu firmy; zahozená karta se u stejné události nevrátí; pravidlo zahozené 3× v řadě se samo vypne a řekne to; člen dostává jen karty svých zakázek bez peněz; karty z LLM s nízkou jistotou se nezobrazí jako hotové. **Test ticha v CI**: simulace 90 dní pro tři archetypy firem s tvrzením „OSVČ ≤ 1,2 karty denně a ≥ 40 % dní prázdných“; nové pravidlo, které hranici překročí, CI neprojde.

Učení je per firma, strukturované a průhledné (`company_ai_preferences`): výchozí hodnota (splatnost, platnost, pozdrav, podpis) se naučí po 3 shodných úpravách a vždy s potvrzovací kartou; ruční hodnota se učením nepřepíše; nic z obsahu zpráv zákazníků a nic napříč firmami.

## Considered Options

- Proaktivita přes LLM agenta, který „sleduje“ firmu: zamítnuto, drahé, nepředvídatelné, netestovatelné a přesně to, co ve starém systému bobtnalo.
- Automatické odesílání upomínek podle šablony (Fakturoid): zamítnuto, porušuje ADR 0007 a řemeslníci je ze strachu z tónu nezapínají.
- Push „zákazník otevřel nabídku“ (Q27): zamítnuto, informace bez akce; nahrazuje ji štítek na zakázce a karta po 3 dnech ticha.
- Vektorová paměť firmy (pgvector): zamítnuto, paměť firmy je výčet, ne korpus.

## Consequences

- Mění Q27 a Q31; přidává do CONTEXT.md pojem Hlídač (Avoid: autopilot, agent, notifikace) a frontu „Co dál“.
- Upomínka dostane stav koncept → odeslaná (`CreateReminderDraft` s kartou, `SendReminder` bez `#[AiTool]`).
- Fronta je předpočítaná: otevření aplikace je jeden dotaz, žádné generování při otevření.
- Hlídač běží jako `Actor::system(company)` jen pro čtení a zápis karet; akce vykonává až člověk přes `ExecuteCard`.
