# Jádro asistenta: co Bára v tahu dostane a kdo to čte

> **Stav k 25. 12. 2026:** stránka popisuje cílový stav jádra dohodnutý po třech kolech návrhu. Na `main` zatím neplatí celý; zavádí ho po krocích #2375, #2373, #2376, #2372, #2377 a #2378 (pořadí v #1819), nakonec #2371. Podrobný záznam návrhu včetně ověření v kódu a zamítnutých variant je v `docs/architektura/assistant-core-navrh-2026-12-25.md`.


Mapa pro každý PR do `Assistant/Internal`, `Assistant/Context`, `Assistant/ToolMemory`,
`Assistant/ClaimChecks` a `Assistant/Outgoing`. Rozhodnutí jsou v ADR 0040 (retence), 0041 (port
`Ai`), 0049 (karta jako čekající krok); tady je jen to, jak do sebe zapadají.

## Tok jednoho tahu

1. **Kontext** (`TurnContext::build()`): vrstvy 1–6 z režimu, firmy, subjektu, paměti nástrojů
   a vstupů. Skládá se jednou; obnovený tah ho neskládá znovu.
2. **Volání modelu**: celý `Prompt` a odpověď se uloží do `model_calls` v kanonickém formátu.
3. **Nástroje** (`ToolCalls`): brána, krok s rozhodnutím, provedení, krok s výsledkem. Výsledek jde
   modelu jako `ToolResult` a (čistý text) do paměti nástrojů pro další tahy.
4. **Další volání modelu** s prodlouženým rozhovorem, dokud model volá nástroje.
5. **Odpověď** (`OutgoingText`): formální kontrakt, kontrola tvrzení, po nálezu její nezávislé opakování, pak
   odeslání nebo karta.
6. **Karta** je čekající krok rozhovoru (ADR 0049): tah na člověka nečeká, akci provede
   vykonavatel mimo tah a stav ověří kód při provedení.

## Jediný zdroj pravdy

**Co model v tahu dostal, říká uložený `Prompt` posledního kroku `model_reply`.** Nic jiného.
`Prompt` je anotovaný: vedle textu nese původ svých částí.

| Část | Kde v `Prompt` | Původ |
|---|---|---|
| ústava, režim, firma | `stablePrefix[0..2]` | kód a nastavení firmy |
| stálá paměť | `stablePrefix[3]` + `annotations.standing_memory`: ID vzpomínek v segmentu | paměť Báry |
| subjekt a historie | `system` + `annotations.subject_parts`: jména částí, které subjekt do popisu vložil | rozhovor |
| paměť nástrojů | `system` + `annotations.tool_memory`: `[{id, shown: full|stale|marker}]` | `assistant_tool_records` |
| výsledek nástroje, i s větou, kterou k němu připojil nástroj nebo brána (čekající karta) | `ToolResult::$content` | nástroj |
| vybavená paměť u výsledku | `ToolResult::$notes` s původem `recalled` | paměť Báry |
| rada režimu, připomínka zápisu, useknutá odpověď | `ToolResult::$notes` s původem `core` | jádro |

Text pro model (`content` a poznámky oddělené prázdným řádkem) skládá `ToolResult::text()`,
berou ho odtud překladače providerů. Podklady kontroly čtou části zvlášť: výsledek (`content`) a co se
k němu vybavilo (`recalled`, s větou o původu); radu jádra nedostanou. Anotace se providerovi
neposílají. Je to tatáž dvojice jako `for_prompt_annotated` → `for_prompt` v Codexu:
jeden výběr, dvě čtení.

> Anotace popisují původ a podobu obsahu předaného modelu. Doménový stav, rozhodnutí
> a obchodní pravidla zůstávají mimo ně.

Do anotace tedy patří „záznam X byl vložen celý“, ne „záznam X je platný“ ani „smí doložit
částku“; to počítá kontrola z aktuálního stavu. Port `Ai` anotace jen nese (JSON objekt);
v doméně je čte a zapisuje jediná typovaná třída `Assistant/Context/ContextAnnotations`
(`toolMemory: list<PresentedRecord>`, `shown` je enum; `subjectParts: list<string>`, `standingMemory: list<string>`). Jména částí
popisu jádro jen přenáší ze `SubjectDescription`; zná je subjekt a jeho čtenář (`history` jen hledání
v šuplíku: `DrawerSearchThread::KEY` a `DrawerSearchFollowUp`). Chybějící údaj znamená „nevím“:
kontrola se spustí a dřívější výsledek částku nedoloží.

Ostatní sklady pravdu o kontextu nedrží:
- `assistant_turn_steps`: kostra kroků bez obsahu (obnova, deník, výmaz).
- `assistant_tool_records`: čistý výsledek nástroje a čeho se týká, pro další tahy (14 dní).
- `conversation_entries`, `room_messages`: co viděl člověk.

## Kdo co čte

- **Obnova tahu** (`TurnRestore::resumed()`): `Prompt` a odpověď posledního kroku.
- **Kontrola odpovědi**: jeden `RestoredTurn` na jedno vyhodnocení kandidátní odpovědi
  (`TurnRestore::turn()`): kroky, `Prompt`, úspěšná volání s výsledky a anotace. Vytvoří ho
  `OutgoingText`, dostanou ho `OutgoingChannel::checks()` i `evidence()` a přes ně `CheckFacts`,
  `MeasuredReads` a `TotalsCheck`. Je líný: kroky i uložené volání načte až první, kdo se
  zeptá, a nejvýš jednou. Kanál, který se neptá, nic nenačte. Žije jen po dobu toho
  vyhodnocení, žádná cache.
- **Opora z dřívějších tahů**: ID z `annotations.tool_memory` se `shown: full`, záznamy se načtou
  podle ID, jen zapsané nejpozději se začátkem tahu (`created_at`, na mikrosekundy; řádek, který
  později přepsalo obnovené volání, nese jiný výsledek než `Prompt`), a ověří je
  `SnapshotVersions::changed()`.
- **Stopa pro výmaz** (`TurnReferences`): ID z výsledku, která `ToolCalls` už má; verze nepočítá.

## Pravidlo o předávání

> Informace, kterou jádro jednou získalo nebo vytvořilo, se předává dál ve strukturované podobě.
> Každé její nové načítání, dopočítávání nebo zpětná rekonstrukce z textu musí mít konkrétní
> důvod, napsaný v PR.

## Nález kontroly ověří opakování

Jedno pravidlo pro všechny cesty jedné kontroly, na jednom místě (`ClaimCheck::verdict()`, #2381): najde-li kontrola
nález, zavolá se ještě jednou s týmž vstupem a platí verdikt druhého volání celý, nálezy i odpovědi na otázky volajícího.
Platí pro odchozí text (`OutgoingText`) i pro částku zapisovanou do paměti jako řečenou (`SaidAmount`). Bez nálezu text
projde; s nálezem jde dosavadní cestou volajícího (další pokus, karta, záloha; u paměti vlastní postřeh).

- U peněz rozpor text nepustí (zakladatel 25. 12. 2026: „U peněz rozpor = karta (Doporučeno)“): najde-li první kontrola nález
  a opakování ne, platí první verdikt. Peníze pozná kód ze značky `StatesMoney` na druhu tvrzení a na oblasti, kterou Bára
  zprávu označí, `CheckedText` ji dá do `Draft::$money`; `SaidAmount` je o penězích vždy. Z textu se nic nečte, takže cenu řečenou
  bez takového tvrzení nebo označení pravidlo nepokrývá.
- Opakování běží jen po nálezu a nejvýš jednou na posouzený text. Podklady se podruhé neskládají.
- První nález nedostane: posuzuje nezávisle. Bára o vyvráceném nálezu neví.
- Nález, který zná kód (návrh nad stropem brány, nevyplněné místo), se modelem neověřuje.
- Soustavný omyl opakování nespraví (měření v #2361 se starším pokynem kontroly a bez částek: ze 40 oprávněných
  nálezů potvrdilo 40, z 15 omylů vyvrátilo 6). Chyba podkladu se opravuje v podkladu.
- Co kontrola najde jen někdy, projde s opakováním častěji. Měření u peněz (Haiku, 25. 12. 2026, PR #2407): špatná částka
  napsaná číslem se zastavila 40× ze 40 s opakováním i bez něj; stará cena z ověřeného tvrzení o nabídce („Nabídka vychází
  na {claim:1}“, řemeslník mezitím řekl nižší) 10× z 20 první kontrolou a jen 4× z 20 i s opakováním.

## Garance čerstvosti částek

| Odkud částka je | Co garantujeme | Kdo hlídá |
|---|---|---|
| výsledek nástroje v tomto tahu | stav ve chvíli čtení | nikdo dál; odpověď je snímek k té chvíli |
| výsledek z dřívějšího tahu | záznam se od čtení do sestavení podkladů kontroly nezměnil (rozhodnutí 24. 12. 2026: „Ano, i z dřívějšího tahu“) | `SnapshotVersions` |
| paměť Báry, stálá, vybavená i přečtená nástrojem | nic o čerstvosti; jako fakt dokládá jen to, co řekl člověk, vlastní postřeh jen jako domněnka (rozhodnutí 25. 12. 2026: „Ne jako fakt“) | věta o původu u vzpomínky a kontrola částek; při zápisu `SaidAmount` |
| součet (`get_total`) | nepřehrává se, vždy nové čtení | `ToolOutcome::inputOnly()` |
| akce s penězi nebo zprávou | stav ve chvíli provedení | kód akce a vykonavatel karty |

Výsledek, který neříká, čeho se týká, dává oporu jen v tahu, kdy vznikl. Stav ve chvíli odeslání
negarantujeme nikde mimo akce. Výsledek volání, které obnovený tah provádí podruhé, je v dalších
tazích dřívější stav (viz hranice čtení, bod 5). V pochybnosti výsledek oporou není.

### Jak se pozná změna (hranice čtení)

`seq` v logu se přiděluje při zápisu, ale commituje mimo pořadí (`Events/Internal/Cursor.php`).
Verze záznamu proto není `seq`, ale hranice transakcí:

1. Před během nástroje `ToolCalls` zachytí `B = pg_snapshot_xmin(pg_current_snapshot())`
   (`EventLog::boundary()`), dřív než nástroj cokoli přečte.
2. S výsledkem se uloží `B`, ID záznamů, kterých se týká, a ID **všech** akcí, které proces během
   volání provedl (`InvocationTrail`). Jedno volání běžně provede víc akcí pod odvozenými klíči
   (koncept, položky a karta u `propose_invoice`); jedno ID z výsledku by ostatní vydávalo za cizí.
3. Výsledek je **změněný**, když v logu existuje událost, která některý z těch záznamů mění
   (vlastní agregát nebo `ChangesLinkedRecord`, mimo `LeavesRecordUnchanged`), má `tx_id >= B`
   a její `causation_id` není žádná z akcí volání. Které záznamy typ mění, říká značka na typu; typ
   s ID jiného záznamu bez značky a bez zapsaného rozhodnutí shodí `tests/Arch/EventRecordEffectsTest.php`.
   Čtení zakázky tak zastará i odesláním, přijetím, odmítnutím a stažením nabídky a změnou termínu,
   čtení člověka založením jeho zakázky a změnou zákazníka zakázky (#2384). Záznam, jehož data výsledek nese
   vložená, hlídá výsledek sám (`ToolOutcome::watching()`): návrh faktury tak zastará změnou nákladu, jehož
   nerozhodnutou účtenku vypsal; událost nákladu proto značku pro zakázku nepotřebuje.
4. `B` větší než `pg_snapshot_xmax` aktuálního snímku (obnova databáze ze zálohy) = změněný.
5. Volání, kterému se vrátil **uložený výsledek**, dostane `B = 0`: volání, které obnovený tah
   provádí podruhé (verdikt z kroku, `$resumed`), a volání, jehož akce se neprovedla znovu
   (`Result::$replayed` z `Actions::run()` i `Actions::completed()`; klíč ze zprávy, druhé volání
   z téže zprávy). Uložený výsledek je starší než jakákoli hranice zachycená teď. S `B = 0` je cizí
   každá dřívější událost jeho záznamů, a protože skutečný záznam nějakou zpravidla má (vznikl jinou
   akcí), je takové volání v dalších tazích dřívější stav. Verze se při zápisu nepočítají, jen při
   čtení (kontext, kontrola).

**Proč je to správně.** Tvrzení: výsledek označený za platný neminul žádnou cizí změnu svých
záznamů. Každá transakce s `tx_id < B` v okamžiku zachycení skončila (definice `xmin` snímku).
Když commitovala, vidí ji každý pozdější snímek; spojení čte v READ COMMITTED, takže každý dotaz
nástroje má snímek pořízený až po zachycení a výsledek ji obsahuje. Cizí transakce, kterou nástroj
vidět nemusel, má tedy `tx_id >= B`. Událost a změna stavu se commitují v jedné transakci
(`EventLog` zapisuje jen uvnitř `Actions::run`) a `tx_id` plní databáze (`pg_current_xact_id()`),
takže každá taková změna má v logu událost s `tx_id >= B` a pravidlo 3 ji zachytí. Vlastní
události volání vyloučit smíme: nástroj skládá výsledek po svých zápisech a ví o nich.
Chyba je možná jen na bezpečnou stranu: událost s `tx_id >= B`, kterou nástroj stihl přečíst,
označí výsledek za změněný zbytečně (běžně milisekundy; déle, jen když v databázi právě běží
dlouhá zápisová transakce, která drží `xmin`).

**Protipříklad, na kterém selhává porovnání podle `seq`.** Transakce A zapíše platbu faktury
(`seq` 100) a necommitne; B commitne jinou událost téže faktury (`seq` 101); nástroj přečte
fakturu s B a bez A a uloží verzi 101; A commitne. Podle `seq` je 100 > 101 nepravda a výsledek
platí navždy. Podle hranice je `B` nejvýš transakce A, platba má `tx_id >= B` a výsledek je
změněný. Druhý protipříklad je uložený výsledek: po pádu tahu, nebo když model v téže zprávě
zavolá nástroj s klíčem ze zprávy podruhé (`record_cost` 500 Kč, oprava nákladu, znovu
`record_cost`), se vrátí výsledek z prvního provedení. Verze spočítaná až teď už cizí změnu
obsahuje a stará částka by nikdy nezastarala.

**Vědomé meze.** Co po čtení udělal jiný proces, je cizí, i když to volání samo spustilo: kartu
vyřízenou dohodou provede vykonavatel mimo tah (ADR 0049), jeho události mají `tx_id >= B`
a výsledek takového volání je v dalším tahu dřívější stav, ať vykonavatel doběhl během čekání
nástroje, nebo po něm. Opora částky se tím neztrácí: výsledek nástroje po vyřízení dohodou údaje
dokladu nenese (částka přijde zvlášť jako vstup o výsledku karty), značka stojí 74 znaků na
výsledek a žádné čtení nevynucuje. Akce vykonavatele by šly poznat z klíče (`proposal:{id}:…`),
ale stejné klíče má i pozdější schválení čekající karty řemeslníkem, které výsledek „karta čeká“
zastarat má; rozlišení by chtělo údaj navíc u výsledku a spojení s `action_invocations` při každém
čtení. Přesnější obnova (hranice uložená v kroku s rozhodnutím brány, který vzniká před provedením)
je možná později; stojí sloupec v `assistant_turn_steps`. Hranice z jiné databáze (pravidlo 4) se
pozná, jen dokud ji nový cluster nedožene; v okně paměti 72 hodin to nenastane. Vazby čtené
z payloadu (`job_id`, `original_document_id`, `supersedes_id`, `from_person_id`,
`customer_person_id`, `previous_customer_person_id`) nemají index (`TODO(#2386)`).

Předpoklady, které hlídá test: událost a změna stavu se commitují v jedné transakci (`EventLog`);
hranice je první dotaz volání, nástroj tedy nečte nic před ní; čtení neběží ve snímku starším než
hranice (spojení aplikace je READ COMMITTED a volání neběží v obalové transakci).

## Na co se váže věta řemeslníka, když čeká karta

Kterou kartu věta myslí, posuzuje model (`answer_card`); kód hlídá hranici (`CardInReach`).
Jedna definice:

> Věta smí vyřídit kartu, na kterou ukazuje poslední odpověď Báry. Když odpověď nesla otázku
> položenou nástrojem (`question_cards`), ukazuje jen na karty té otázky; otázka o ničem z čekajících
> věcí neukazuje na žádnou. Když otázku nástrojem nenesla, ukazuje na karty, které její tah
> předložil (`PresentedCards`). Viditelnost karty sama souhlas nedokládá.

Otázku s odpovědí ano/ne klade Bára nástrojem; text otázky kód nečte (ADR 0041). Nový způsob, jak
tah kartu „předloží“, se přidává do `PresentedCards`, ne výjimkou v nástroji.

## Výkonnostní rozpočet

Optimalizuje se úspěšně dokončený scénář při zachování správnosti, bezpečnosti a produktových
požadavků. Zhoršení sledované veličiny je dovolené, když má v PR doložený důvod a vyhodnocený
dopad na celý scénář (dotaz navíc, který ušetří volání modelu, je zlepšení). Limity jednotlivých
veličin se stanoví až z naměřených čísel.

| Veličina | Odkud ji vzít dnes |
|---|---|
| SQL dotazy na volání nástroje | test s `DB::listen` pro čtení záznamu, výpis, `get_total`, zápis akcí |
| SQL dotazy na tah a na vyhodnocení odpovědi | tentýž test přes celý tah se slepým fake modelu |
| volání modelu na tah | počet kroků `model_reply` v `assistant_turn_steps` |
| volání kontroly na tah | `model_calls` podle `purpose` kontroly |
| vstupní tokeny a cena na tah | `model_calls.input_tokens`, `cache_read_tokens`, `cache_write_short_tokens`, `cache_write_long_tokens`, `cost_microusd`; součet tahu v `assistant_turns.cost_microusd` |
| latence modelu a doba do prvního textu | `model_calls.latency_ms`, `first_text_ms` |
| latence nástrojů | `assistant_turn_steps.latency_ms` |
| latence harnessu bez LLM | doba tahu minus délka sjednocení časových intervalů jeho volání modelu (začátek a `latency_ms`); souběžná volání se nesčítají, jinak vyjde režie záporná |
| P50 a P95 do první odpovědi | čas vstupu proti času odchozí zprávy; dotaz nad existujícími tabulkami |
| cena scénáře | součet `cost_microusd` tahů živé zkoušky |

Žádná nová infrastruktura: jeden test počítající dotazy a jeden uložený dotaz nad `model_calls`,
`assistant_turns` a `assistant_turn_steps`, puštěný po každé živé zkoušce.

### Výchozí čísla

Jeden tah řemeslníka se slepým fake modelem (bez klíčů a útraty), měřeno 25. 12. 2026 nad `main` `b082b656c`
v CI. Zopakuje ho jeden příkaz, řádky tabulky vypíše na chybový výstup:

`docker compose run --rm test vendor/bin/pest tests/Integration/Assistant/Baseline`

| Scénář | volání modelu: tah + kontrola | dotazy celkem | před prvním voláním modelu | během nástroje | před kontrolou | po kontrole | znaky požadavků tahu | znaky požadavku kontroly | harness | nástroj |
|---|---|---|---|---|---|---|---|---|---|---|
| bez nástroje | 1 + 0 | 201 | 132 | 0 | 0 | 69 | 186313 | 0 | 238 ms | 0 ms |
| čtení záznamu | 2 + 1 | 277 | 132 | 19 | 41 | 54 | 373375 | 6005 | 248 ms | 20 ms |
| výpis | 2 + 1 | 288 | 132 | 30 | 41 | 54 | 373208 | 5790 | 253 ms | 26 ms |
| součet (`get_total`) | 2 + 1 | 263 | 132 | 11 | 41 | 48 | 374673 | 5709 | 303 ms | 10 ms |
| zápis akcí (`record_payment`) | 2 + 0 | 325 | 132 | 87 | 0 | 69 | 373024 | 0 | 278 ms | 60 ms |
| další tah po čtení záznamu | 1 + 1 | 230 | 133 | 0 | 43 | 54 | 187462 | 6132 | 182 ms | 0 ms |
| čtení záznamu, nález kontroly nepotvrzený opakováním (#2381, změřeno nad `4043f2688`; bez nálezu tam má kontrola 7163 znaků) | 2 + 2 | 277 | 132 | 19 | 41 | 54 | 373409 | 14326 | 222 ms | 12 ms |

- **Dotazy** jsou všechny dotazy spojení aplikace během běhu tahu, i nastavení firmy na spojení (`set_config`);
  zápis kroků a `model_calls` jde jiným spojením a nepočítá se. „Před prvním voláním modelu“ je převzetí tahu
  a sestavení kontextu dohromady, „před kontrolou“ a „po kontrole“ se dělí voláním kontroly odpovědi (bez kontroly
  je všechno od poslední odpovědi modelu „po kontrole“). Zbytek do „celkem“ leží mezi voláními modelu mimo nástroj.
- **Znaky** jsou délka uloženého kanonického požadavku (`model_calls.request`), součet přes volání tahu. Jsou to
  znaky, ne tokeny, a nejsou totéž, co posílá překladač providera: slouží k porovnání před a po.
- **Harness** je doba běhu tahu mimo sjednocení intervalů volání modelu. Počátek se odečte při vstupu do
  odpovědi fake ze stejných monotónních hodin jako délka tahu. Délka je `latencyMs` z měření volání, tatáž hodnota jako `model_calls.latency_ms`.
  Překryv se odečte jednou, zaokrouhlení za koncem tahu se ořízne. V původním měření v tabulce byla volání
  sériová a odečítal se součet latencí. **Nástroj** je
  `assistant_turn_steps.latency_ms`. Obojí je jeden běh na runneru GitHubu a mezi stroji i běhy kolísá;
  dotazy a kola vyšly ve dvou bězích nad `ae87e28ee` stejně, znaky se lišily nejvýš o 16.
- **Neměřeno**, protože to bez živého modelu nejde: vstupní tokeny, čtení a zápis cache, cena tahu i scénáře,
  latence modelu, doba do prvního textu a P50 a P95 do první odpovědi.

### Vstupní tokeny z uložené živé zkoušky

Pro jeden měřený úsek zadej do parametru `$1` pole UUID všech jeho volání včetně kontrol.
Použij jen volání daného úseku a firmy ve stávajícím kontextu firmy. Samotné kroky `model_reply`
neobsahují všechny kontroly. Dotaz nevolá model. Vrátí součet jen pro úplný seznam dostupných
záznamů se známou spotřebou. Prázdný vstup, chybějící záznam, fake nebo neúplná spotřeba nedají řádek.
Opakované ID se započítá jednou. Vstup bez cache a čtení i zápisy cache se podle `Usage` sčítají.

```sql
WITH wanted AS (SELECT DISTINCT unnest($1::uuid[]) AS id)
SELECT count(*) AS calls,
       sum(input_tokens) AS uncached,
       sum(cache_read_tokens) AS cache_read,
       sum(cache_write_short_tokens + cache_write_long_tokens) AS cache_write,
       sum(input_tokens + cache_read_tokens + cache_write_short_tokens + cache_write_long_tokens) AS total_input
FROM wanted w LEFT JOIN model_calls c ON c.id = w.id
HAVING count(*) > 0 AND count(*) = count(c.id)
   AND count(DISTINCT c.company_id) = 1 AND count(*) = count(c.company_id)
   AND bool_and(c.provider <> 'fake' AND c.usage_state = 'complete'
       AND c.input_tokens + c.output_tokens + c.cache_read_tokens
           + c.cache_write_short_tokens + c.cache_write_long_tokens > 0);
```

## Čtyři otázky pro review jádra

1. Potřebujeme tu schopnost? (odkaz na rozhodnutí nebo ADR)
2. Potřebuje vlastní mechanismus, nebo ji unese existující?
3. Nemáme ta data už jinde ve strukturované podobě?
4. Kolik práce přidá na každý tah a na každé volání nástroje? (počet dotazů testem)

## Co se nesmí

- Hledat nebo rozebírat vlastní text: `str_contains` nad promptem, `explode` nad výsledkem,
  poznávání bloku podle hlavičky.
- Počítat totéž dvakrát v jednom volání nástroje nebo v jednom vyhodnocení odpovědi.
- Lepit různé původy do jednoho řetězce dřív než v překladači providera.
- Přidat kontrolu nebo metadata bez odpovědi na čtyři otázky.
- Dát do anotací doménový stav, rozhodnutí nebo obchodní pravidlo.
- Porovnávat pořadí událostí podle samotného `seq`.
- Větvit jádro podle druhu nástroje, záznamu nebo události.
- Dát výsledku z obnoveného volání novou hranici čerstvosti.
- Nechat paměť zvýšit důvěryhodnost: co Bára zapsala sama, není oporou jako fakt (po rozhodnutí zakladatele).

### Co se kterým krokem smaže
| Krok | Přibude | Smaže se |
|---|---|---|
| 1 (#2373) | hranice čtení (`EventLog::boundary()`) zachycená v `ToolCalls` před během, u obnoveného volání `0`; seznam akcí volání (`InvocationTrail`); vazba se čte z pole payloadu, které typ události jmenuje | `SnapshotVersions::column()` s `Str::uuid7()`; druhé volání `SnapshotVersions::of()` v `TurnReferences`; výpočet verzí při zápisu (`latest()` v `of()`); porovnání podle `seq` v `changed()`; TODO v `ToolMemory.php:85-86` |
| 2 (nový) | `RestoredTurn` (líná hodnota, vrací `TurnRestore`) | opakovaná načtení téhož promptu a kroků na cestě kontroly; `Container` v `MeasuredReads`. `TurnRestore::prompt()` a `succeeded()` zůstanou, kde mají jiného volajícího |
| 3 (#2372) | `ContextAnnotations`; volitelný klíč `annotations` v `Prompt` a kodeku (bez nové verze formátu, stejně jako `tool_usage` a `mode`, `Codec.php:44-47`) | `ToolMemoryBlock::in()`; `str_contains` v `ToolMemory::unchangedIn()`; druhé čtení okna paměti a druhé formátování záznamů při kontrole; veřejné `ToolMemoryBlock::entry()` |
| 4 (nový) | `ToolResult::$notes` (volitelný klíč bloku), skládání v `ToolResult::text()` | lepení v `ToolCalls.php:241` a `TurnContext.php:152`; `explode("\n\n")` v `MeasuredReads.php:54` |
Proč poznámky patří do `ToolResult` a ne do kroku tahu: obnovený tah volání provede znovu a krok s výsledkem nepřepíše (`ToolCalls.php:205-207`). Hranice uložená v kroku by pak neseděla na text, který model dostal. Údaj o původu musí cestovat s textem.
Žádná třída `PreparedContext` nevznikne. Anotovaným kontextem je sám `Prompt`, krok „odstraň metadata“ je překladač, který už existuje. Kdyby review odmítlo klíč `annotations` v portu `Ai`, náhradou je sloupec na `assistant_turns` zapsaný při sestavení kontextu; pak jsou ale sklady pravdy dva.
