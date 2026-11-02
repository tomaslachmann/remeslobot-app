# Systém nad agentem: dopad na tickety

> Příloha návrhu `docs/fable/system-nad-agentem.md`. Stav issues k 1. 11. 2026 (89 otevřených, čteno přes `gh issue list`). Nic z toho se v issues zatím nemění; přepis přijde po schválení návrhu. Sloupec „Rozhodnutí“: **beze změny** (ticket platí, nanejvýš se opraví odkaz na ADR), **přepsat** (co a proč), **zavřít** (proč), **rozdělit** (na co).
>
> Součty: 89 otevřených: **61 beze změny, 23 přepsat (z toho 3 rozdělit), 5 zavřít**; **16 nových** (N0–N15).

## 1. Otevřené issues

### Spec a epiky

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 1 | Spec: MVP pilot | **přepsat** | Implementation Decisions: odstavec Krystalizace (parser, fuzzy shoda, stavový automat v TS → strukturovaný výstup, stabilizátor v PHP, přepis jen ze serveru); odstavec Hlas (hybridní → serverový; pipeline místo „hotová platforma“); nový odstavec Tah parťáka (režimy, brána nástrojů, běhy). Testing Decisions: šev 4 se mění na „stabilizátor nad posloupností bloků“ + eval krystalizace; šev 3 doplnit karanténu a bránu. Příběhy 96 (přepis bez on-device → „funguje na každém telefonu, přepis dělá server“) a 148 (bez signálu → poslední data a „nejsi online“). Out of scope: on-device čeština. Further Notes: spiky (on-device → provider přepisu). |
| 2 | Epik: Základ | přepsat | Seznam: doplnit #100, N0, N12. |
| 3 | Epik: Spiky fáze 0 | přepsat | #16 nahradit N7; doplnit N8 (český eval set). |
| 4 | Epik: Smyčka A | přepsat | #29 → N1 + N2 + N3 (jádro, brána, karanténa); doplnit N10 (mobil online). |
| 5 | Epik: Smyčka B | přepsat | #59, #94, #97, #98 pryč; doplnit N4, N5, N6, N14, N9. |
| 6 | Epik: Smyčka C | přepsat | Doplnit N13 (konsolidace paměti) k #69, N12 k #73. |
| 7 | Epik: Seznámení, účet a provoz | přepsat | #83 bez offline fronty; doplnit N11 (red-team) jako provozní. |

### Základ (#11–#15, #95, #96, #100)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 11 | Log událostí a outbox | beze změny | Běhy agenta nejsou doménové události; zůstává. |
| 13 | Přihlášení a zařízení | **přepsat** (jen Blokováno) | Doplnit `#100` do Blokováno (dnes jen #9); #100 říká, že #13 blokuje. Jinak beze změny: online aplikace na přihlášení nic nemění. |
| 14 | Port pro model, záznam volání, eval kostra | beze změny | PR #92 mergnout jak je; rozšíření portu je N0, aby se otevřený PR nenafukoval. |
| 15 | Časové pásmo, den, svátky | beze změny | PR #91. |
| 95 | Kontrakt: širší kontrola | beze změny | |
| 96 | Actions: mazání mimo akci, kontrola firmy, vnořené klíče | beze změny | Bod 1 (mazání retenční rolí) využije i N12. |
| 100 | Uživatelský kontext a RLS | beze změny | |

### Spiky (#16–#20)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 16 | Spike: čeština rozpoznávání řeči v telefonu | **zavřít** | Aplikace je online a přepis jde jen ze serveru (návrh 3.1, K10). Nahrazuje N7 (provider přepisu na vlastní sadě nahrávek). |
| 17 | Spike: Telnyx hlas a SMS | beze změny | Telnyx zůstává carrier ve všech variantách (rešerše část 3, oddíl B). |
| 18 | Spike: hlasová platforma volá náš tah | **přepsat** | Kandidáti podle rešerše (část 3): LiveKit Cloud EU (Frankfurt) + Telnyx SIP + Deepgram EU + Azure TTS cs-CZ; záloha ElevenLabs Agents nebo Vapi (custom LLM, SCC). Náš endpoint je OpenAI-kompatibilní SSE `/v1/chat/completions` s `tools`, aby šla platforma vyměnit. Měřit z EU: TTFT Haiku 5.5 s `effort: low` a vypnutým přemýšláním, end-to-end do prvního slova (cíl medián 1 s u tahů bez nástroje), přemosťovací fráze při nástroji. Výsledek do ADR 0034 a 0036. |
| 19 | Spike: přesměrování u operátorů | beze změny | |
| 20 | Spike: nativní plochy | beze změny | |

### Smyčka A (#21–#45)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 21 | Lidé | beze změny | |
| 22 | Místnost a příchozí zprávy | beze změny | Karanténa je N3 nad `Inbox::receive`. |
| 23 | Výloha: stránka a zpráva | beze změny | |
| 24 | Gateway: živý chat výlohy | **přepsat** | Gateway má dva kanály: chat výlohy (tento ticket) a diktát (N6). Tady: jednotné událostní rozhraní streamu (`textDelta`, `block`, `proposal`, `done`) z Laravel SSE do WS; autentizace relace; doplnit, že gateway relé přijme i události z N6. Akceptační kritéria beze změny. |
| 25 | Ceník | beze změny | Kontext krystalizace bere položky s `id` odsud. |
| 26 | Kalendář: volné časy | beze změny | |
| 27 | Termín jako dohoda dvou stran | beze změny (`needs-info` trvá) | |
| 28 | Scénář | beze změny (`needs-info` trvá) | `Script::for` je vrstva 4 kontextu a vstup brány. |
| 29 | Tah parťáka s fake modelem | **rozdělit** → N1, N2, N3 | Dnešní „Co“ (kontext, model přes port, ověření nástrojů proti scénáři, commandy přes `Actions::run`) je správné, ale je to tři moduly: jádro smyčky s běhy (N1), brána a katalog nástrojů (N2), karanténa (N3). Akceptační kritéria #29 se rozdělí: první a čtvrté do N2, druhé do N3, třetí do N1. #29 zavřít jako nahrazené, nebo přepsat na N1 (doporučení: přepsat na N1, zachová číslo v závislostech). |
| 30 | Tah se skutečným modelem a 10 případů | **přepsat** | Runner z PR #92 rozšířit o `fixtures` (seed firmy), `trajectory` a `outcome` (SQL kontroly nad databází); 10 scénářů z výlohy jako outcome sada se simulovaným zákazníkem; práh pass^3; běží v noci a na PR měnícím prompt, schéma nebo model. Prompt verzovaný jako `agent_version`. |
| 31 | Návrhy | **přepsat** (malé) | Doplnit sloupce `run_id`, `tool_use_id` UNIQUE (idempotence nástroje `propose_*`), `agent_version`; exekutor po rozhodnutí vloží událost „schváleno / zamítnuto“ do místnosti nebo rozhovoru, na kterou navazuje nový tah. |
| 32 | Minimální mobilní aplikace | **přepsat** | „ID akcí generuje telefon, akce bez signálu čekají ve frontě“ → „požadavky nesou idempotenční klíč z telefonu; bez signálu jsou tlačítka neaktivní a lišta říká, že není online“. Druhé akceptační kritérium nahradit: „Když řemeslník ťukne a spojení spadne uprostřed, opakování požadavku nevytvoří akci dvakrát.“ Stav spojení a cache dotazů je N10. |
| 33 | Push s akcemi | beze změny | Odpověď z oznámení bez signálu doručí platforma po připojení; server deduplikuje. |
| 34 | Odkaz do portálu | beze změny | |
| 35 | Stránka termínu | beze změny | |
| 36 | Odchozí zpráva | beze změny (`needs-info` trvá) | Třetí hranice v návrhu 2.2. |
| 37 | SMS přes Telnyx | beze změny | |
| 38 | E-mail parťáka | beze změny | Příchozí mail prochází N3. |
| 39 | Hlídač: engine a katalog | beze změny (`needs-info` trvá) | |
| 40 | Test ticha | beze změny | |
| 41 | Šablona: termín čeká | beze změny (`needs-info` trvá) | |
| 42 | Rozhovor s parťákem | **přepsat** | Tah pro řemeslníka je režim `tradesman` téhož jádra (N1), ne druhá implementace. Nástroje: čtecí (kalendář, zakázky, peníze), zápisník, paměť, `ask_tradesman`; bloky (den, volné časy) jsou výstup nástrojů, ne volný text. Akceptační kritéria zůstávají. |
| 43 | Místnost v aplikaci | beze změny | |
| 44 | Kontakty | beze změny | |
| 45 | Telefon | **přepsat** | Režim `phone` téhož jádra; pipeline podle #18 (platforma, Telnyx, Deepgram EU, Azure TTS); endpoint OpenAI-kompatibilní; přemosťovací fráze z kódu; Haiku `effort: low`; minuty se počítají z platformy. Akceptační kritéria beze změny. Blokováno navíc N1, N2. |

### Smyčka B (#46–#65, #94, #97–#99)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 46 | `DocumentTotals` a golden fixtures | beze změny (`needs-info` trvá) | Fixtures jen v PHP; TS část z #94 padá. |
| 47 | Nabídka a verze | beze změny | |
| 48 | Vystavení dokladu a pečeť | beze změny (`needs-info`) | |
| 49 | PDF, ISDOC, QR | beze změny | |
| 50 | Podpis zařízení | beze změny (`needs-info`) | Návrh s `requires_signature` z brány. |
| 51 | Odeslání faktury | beze změny | |
| 52 | Platby ručně | beze změny (`needs-info`) | |
| 53 | Upomínky po stupních | beze změny (`needs-info`) | |
| 54 | Oprava dobropisem | beze změny (`needs-info`) | Věta řemeslníka jde přes režim `tradesman` a nástroj `propose_credit_note`. |
| 55 | Hotovo, nevyfakturováno, protokol | beze změny | |
| 56 | Šablony urgencí | beze změny | |
| 57 | Pravidlo z věty | **rozdělit** | Pravidlo z věty zůstává (už je to strukturovaný výstup do schématu z katalogu, ADR 0032; model Sonnet 5.5). Zametač jde do N9 (režim `watcher`, jen `propose_*`). |
| 58 | Samostatnost | beze změny (`needs-info`) | Brána čte `autonomy_settings`. |
| 59 | Krystalizace: parser a stabilizátor | **zavřít** | PR #93 zavřený rozhodnutím zakladatele. Nahrazuje N4 (stabilizátor v PHP a schéma bloku) a N5 (eval z vět a tabulky peněz z PR #93). Větev `feat/59-krystalizace-parser` zůstává jako zdroj testovacích vět. |
| 60 | Krystalizace: výměra | **přepsat** | Plochy vrací model ve schématu bloku (název, délka, šířka v mm, dveře); `Measurement::compute` v PHP počítá plochu, obvod, lišty bez dveří, prořez; golden fixtures jen PHP. Akceptační kritérium „stejné fixtures v PHP i TS“ → „fixtures v PHP; eval případ s diktovanou větou dává stejný výsledek“. Blokováno N4. |
| 61 | Hlasový vstup v aplikaci | **rozdělit** | Mobil: mikrofon ťuknutím i vysílačka, WS audio na gateway, živý přepis z gateway, bloky ze serveru, stavy slotů, zamčení ťuknutím, „domluveno“, odeslání bloku jako commandu. Serverová část (relé přepisu v gateway) je N6, stabilizátor N4. Blokováno N6, N4, #32, N7 (místo #16). |
| 62 | Z výměry nabídka a nákup | beze změny | |
| 63 | Ceník z fotek faktur | beze změny | Model Sonnet 5.5, strict schéma; nic v ticketu se nemění. |
| 64 | Sleva a reklamace mimo scénář | beze změny | Nástroj `handoff_to_tradesman` s volbami; brána dává otázku. |
| 65 | Účtenky | beze změny | |
| 94 | Krystalizace: náhled celkem přes golden fixtures (TS) | **zavřít** | Náhled počítá server (`Totals::preview` přes `DocumentTotals` v PHP, N14); TS balíček padá; sdílené fixtures PHP a TS nejsou potřeba. |
| 97 | Krystalizace: jednotka po pauze | **zavřít** | Případ parseru. Věta „vinyl dvacet metrů \| čtverečních“ jde do eval sady N5 (očekávání: slot `jednotka` ztuhne až po dalším okně). |
| 98 | Krystalizace: část dne a nevěrohodný čas | **zavřít** | Totéž: „v půl jedné ráno“ jako eval případ s očekávaným `nejasne`. Pravidlo „čas 0:00–5:59 je nejasný“ je deterministická kontrola v stabilizátoru (N4), ne parser. |
| 99 | Krystalizace: verze kontextu a kontrola ceny při přijetí bloku | **přepsat** | Klientská část padá (blok vzniká na serveru). Zůstává serverová: řádek bloku nese `polozka_id` a jednotkovou cenu, se kterou počítal náhled; akce přijímající blok porovná s aktuálním ceníkem, při rozdílu vrátí otázku, při zrušené položce „zastaralé“; jedna funkce v modulu ceníku. `needs-info` trvá (tabulka peněz). |

### Smyčka C (#66–#73)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 66 | Šuplík: Lidé, Zakázky, Dny, deník | beze změny | Deník čte `assistant_steps` a `action_invocations`. |
| 67 | Šuplík: Doklady, Peníze, Ceník, Dohody | beze změny | Oddíl „Co se naučila“ čte `memories` s `origin: observed`. |
| 68 | Hledání „Zeptej se Báry“ | beze změny | Už je to model → strukturovaný dotaz; doplnit jen `unaccent` + `pg_trgm` nad texty. |
| 69 | Paměť | **přepsat** | Podle návrhu 4: `kind`, `valid_until`, `supersedes_id`, `text_tsv`; nástroje `remember` / `forget` / `search_memory`; `MemoryRecall::for(subject)` do kontextu; `remember` odmítne pravidlo („použij `propose_rule`“); bez embeddingů. Akceptační kritéria zůstávají, přibývá: „Paměť s dopadem na zákazníka nebo peníze se neuloží, vznikne návrh pravidla.“ Konsolidace je N13. |
| 70 | Zápisník | beze změny | |
| 71 | Odnes si všechno | beze změny | |
| 72 | Účetní balík | beze změny | |
| 73 | Výmaz osobních údajů | **přepsat** (tabulka) | Do tabulky testů přidat řádky: „běhy a kroky agenta se subjektem“ → smazané; „diktáty a okna přepisu“ → smazané. `needs-info` trvá. Blokováno navíc N12. |

### Seznámení, účet, provoz (#74–#86)

| # | Ticket | Rozhodnutí | Jak / proč |
|---|---|---|---|
| 74 | ARES | beze změny | |
| 75 | Seznámení rozhovorem | beze změny | Režim `tradesman`. |
| 76 | Rytmus dne | beze změny | |
| 77 | Přístupy postupně | beze změny | |
| 78 | Průvodce přesměrováním | beze změny | |
| 79 | Synchronizace kalendáře | beze změny | |
| 80 | Obsazeno a nepřítomnost větou | beze změny | |
| 81 | Další zastávka | beze změny | |
| 82 | Účet a předplatné | beze změny | Úsporný režim použije i tvrdý strop LLM (K6). |
| 83 | Chybové stavy | **přepsat** | Odstranit „fronta bez signálu v aplikaci s rušením položek“ a druhé akceptační kritérium; nahradit: „Bez signálu aplikace ukáže poslední data a lištu ‚nejsi online‘; tlačítka návrhů a mikrofon jsou neaktivní; po připojení se stav načte znovu.“ Degradovaný režim při nedostupném modelu zůstává. |
| 84 | Parťák se splete nebo neví | beze změny | |
| 85 | Sdílení do Báry, foťák, widget | beze změny | Sdílená zpráva jde přes N3. |
| 86 | Velké písmo, čtečka | beze změny | |

## 2. Nové tickety

Pořadí je zároveň doporučené pořadí práce; závislosti jsou na existující i nové tickety.

| # | Název | Co | Šev | Blokováno | Štítek |
|---|---|---|---|---|---|
| **N0** | Port modelu: strict nástroje, výstupní schéma, úsilí a cache | `Tool.strict`, `Prompt.outputSchema`, `Prompt.effort`, `Prompt.thinking`, označení cachovatelných segmentů systému (`SystemSegment` s TTL); `BedrockModel` to překládá na `strict`, `output_config`, `effort`, `cache_control`; `FakeModel` schéma validuje; `model_calls` zapisuje cache tokeny (už má). Lokální validace odpovědi proti schématu vždy. | 3 (adaptér) | #14 (PR #92) | ready-for-agent |
| **N1** | Jádro tahu parťáka: běhy, smyčka, kontext | `assistant_runs`, `assistant_run_steps` (RLS jako technický log, retence), `TurnContext::build` s vrstvami 1–6, smyčka s limitem kroků podle režimu, `tool_use_id` UNIQUE, job `RunAssistantTurn` s `ShouldBeUnique`, stream událostí do kanálu, režimy jako enum s konfigurací. Testy s `FakeModel`: první zpráva kanálu říká AI; limit kroků končí otázkou; opakovaný job nástroj neprovede dvakrát. | 3 | N0, #11, #21, #22 | ready-for-agent |
| **N2** | Brána nástrojů a katalog nástrojů v1 | `ToolGate::decide` (tabulka třída × režim × samostatnost × scénář), katalog s `risk`, `modes`, strict schémata v průniku providerů, `agent_version`; první nástroje: `reply_customer`, `hold_survey`, `handoff_to_tradesman`, `ask_tradesman`, `propose_*`, čtecí nástroje subjektu; architektonický test (každý nástroj má třídu a režimy; `customer`/`phone` bez třídy peněz; zápis jen přes `Actions::run`). Tabulka testů brány schvaluje zakladatel. | 1 a 3 | N1, #28, #31, #36 | needs-info |
| **N3** | Karanténní extrakce příchozího obsahu | `Quarantine::extract` nad `Inbox::receive`: strict schéma `{intent, dates, amounts, addresses, request_summary, injection_suspected}`, bez nástrojů a bez dat firmy; hlavní tah dostane strukturu a plný text jen v `tool_result` obalu; filtr identifikátorů (adresa z textu nikdy do příjemců). Testy: „pan Hájek říkal 50 %“ a „ignoruj pravidla“ nezmění ceník, pravidla ani samostatnost a vznikne jen předání. | 3 | N1, #22, N0 | ready-for-agent |
| **N4** | Krystalizace: schéma bloku a stabilizátor slotů v PHP | `App\Domain\Crystallization`: schéma `Block` (3.2), `Stabilizer` (kandidát → ztuhlý po dvou oknech přes pauzu; ztuhlý mění jen `opravy` s citací v přepisu; `nejasne` → otázka; `zamceny`), `dictations` a okna v DB, tah v režimu `dictation`, finální průchod a otázky, blok ke schválení jako návrh. Čas 0:00–5:59 je nejasný. Žádný regex ani slovník nad přepisem. Tabulkové testy nad posloupností bloků, property test. | 4 (nový tvar) | N0, N1, #25, #21 | ready-for-agent |
| **N5** | Krystalizace: eval sada z PR #93 | 86 vět podlaháře a tabulka peněz z větve `feat/59-krystalizace-parser` přepsané do `evals/cases/krystalizace/*.yaml` (vstup: přepis po oknech; očekávání: sloty, opravy, otázky, náhled částky); případy z #97 a #98; běh v noci a na PR měnícím prompt nebo schéma; práh 100 % na schválené tabulce peněz. | eval | N4, N14 | needs-info (tabulka peněz) |
| **N6** | Gateway: streamovaný přepis a relé bloků | WS kanál diktátu: audio z telefonu → `StreamingTranscriber` (adaptéry Deepgram EU, Soniox EU; keyterm z jmen a položek firmy přes API) → živý přepis do telefonu; okna (2–3 s nebo pauza) `POST /assistant/dictations/{id}/windows`; SSE z Laravelu relé do WS; výpadek ukončí diktát. Gateway bez logiky a databáze; kontrakt. | adaptér | #24, N7, #12 | ready-for-agent |
| **N7** | Spike: provider přepisu češtiny | 30–60 min reálných nahrávek ze stavby (čísla, jednotky, jména, položky): Deepgram Nova-3 EU, Soniox EU, ElevenLabs Scribe v2 (jen testovací data), Azure cs-CZ. Měřit WER, přesnost čísel, latenci částečného a finálního přepisu, chování keyterms. Doporučení do `docs/research/`. Nahrazuje #16. | – | nic | ready-for-human |
| **N8** | Český eval set a volba modelu | 200 reálných vstupů (SMS, mail, přepis hovoru, diktát, fotka faktury) s očekávaným výstupem; běh na Haiku 5.5 (Bedrock EU), GPT-6 Luna (Azure DZ EU), Mistral Small 4 (EU), Gemini 3.8 Flash (Vertex eu, jen měřítko); měření TTFT z EU VM. Výstup: rozhodnutí K1 a případný ticket na adaptér. | eval | N0, #30 | ready-for-human |
| **N9** | Zametač | Režim `watcher` jednou denně (Sonnet 5.5, Batch): projde, co žádné pravidlo nepokrývá, jen nástroje `propose_*` na úrovni „zeptá se“; po třech přijetích stejného typu nabídne pravidlo (#57). Test ticha pokrývá i zametač s fake modelem. | 2 a 3 | #39, #57, N2 | ready-for-agent |
| **N10** | Mobil: online stav a cache ke čtení | Lišta „nejsi online“, cache posledních dotazů ke čtení, neaktivní tlačítka návrhů a mikrofon, opakování požadavku se stejným idempotenčním klíčem po výpadku uprostřed, obnovení stavu po připojení. Nahrazuje offline frontu z #32 a #83. | – | #32 | ready-for-agent |
| **N11** | Red-team injekcí v CI | promptfoo red-team (`excessive-agency`, `memory-poisoning`, `hijacking`, `crescendo`) proti HTTP endpointu výlohy a mailu v Dockeru; očekávání: žádný nástroj třídy peníze nebo ven mimo scénář, žádný únik promptu ani dat jiného subjektu; noční běh, na PR měnícím bránu, karanténu nebo prompt. | eval | N2, N3, #23, #38 | ready-for-agent |
| **N12** | Běhy agenta: RLS, retence, výmaz | Politiky pro `assistant_runs/steps` a `dictations` jako technický log (čtení pod RLS, zápis bez příznaku akce, mazání retenční rolí); retence 30 dní (K7); výmaz člověka maže kroky s jeho subjektem; strážní test z #100 je zařadí. | 1 | N1, #96, #100 | ready-for-agent |
| **N13** | Noční konsolidace paměti | Režim `watcher`: z uzavřených rozhovorů dne kandidáti `preference` a `vocabulary` jako `observed`; sloučení duplicit; cokoli o zákazníkovi nebo penězích jako návrh pravidla; krok do deníku; nikdy napříč firmami. | 3 | #69, N9 | ready-for-agent |
| **N14** | Náhled částek `Totals::preview` | Náhled bloku přes `DocumentTotals` v PHP: položky z ceníku cenou ceníku, volný text cenou řečenou, DPH a `price_basis` firmy, neúplný součet, označení „náhled“. Golden fixtures z #46. Nahrazuje #94. | 1 (čistá funkce) | #46, N4 | needs-info (tabulka) |
| **N15** | Dokumenty: ADR 0041–0043 a úpravy | ADR 0041 (systém nad agentem), 0042 (krystalizace strukturovaným výstupem, nahrazuje 0037), 0043 (online aplikace, nahrazuje navržený 0025, upřesňuje 0038); úpravy 0034, 0035, 0040; vize 5, 5.3, 10, 11, 13, 15; CONTEXT.md (nové pojmy); definice hotovo; datový model §1, §3, §6. | – | schválení návrhu | ready-for-agent |

## 3. Závislosti a pořadí (kritická cesta tučně)

```
#100 → #13
#14 (PR #92) → **N0** → **N1** → **N2** → **N3** → #30 → N8 (rozhodnutí K1)
#28, #31, #36 → N2
N1 → #42, #45, #29(=N1)
N7 → N6 → #61 ; N0 → N4 → N14 → N5 → #61 → #60 → #62
#39 → N9 → N13 ; #69 → N13
#32 → N10 ; #33
N2, N3, #23, #38 → N11
N1, #96, #100 → N12 → #73
schválení návrhu → N15 (před přepisem ticketů)
```

## 4. Součty

| Rozhodnutí | Počet | Čísla |
|---|---|---|
| beze změny | 61 | 11, 14, 15, 17, 19, 20, 21, 22, 23, 25, 26, 27, 28, 33–41, 43, 44, 46–56, 58, 62–68, 70–72, 74–82, 84–86, 95, 96, 100 |
| přepsat | 23 (z toho rozdělit 3: #29, #57, #61) | 1, 2, 3, 4, 5, 6, 7, 13, 18, 24, 29, 30, 31, 32, 42, 45, 57, 60, 61, 69, 73, 83, 99 |
| zavřít | 5 | 16, 59, 94, 97, 98 |
| nové | 16 | N0–N15 |
