---
status: accepted
---

# Soudce evalů běží mimo port: promptfoo s GPT-6.1 Sol nad exportem odpovědí

Odpovědi Báry posuzuje model od jiného poskytovatele, než který je generuje. Rozhodnutí zakladatele 6. 11. 2026: „zalozime ticket a pouzijeme to promptifoo nebo jak se to jmenuje, pouziji open AI na evaluace, jelikoz tady pouzivame anthropic, tka bude nezavislejsi posouzeni.“ a „myslel jsem celkove na posuzoivani evalu“. Rozsah „Jen posuzování (Recommended)“, soudce „Sol, Medium, 30–50 značek (Recommended)“ (#562).

**Výjimka z ADR 0041 je úzká.** Soudce evalů volá OpenAI přímo přes promptfoo, ne přes port `App\Domain\Ai`. Laravel s OpenAI nemluví vůbec: `evals:run` přehraje tahy a zapíše export v kanonickém formátu (ADR 0041, #565), promptfoo je samostatný proces nad tímto souborem. Bára, simulovaný zákazník, model pro evaly a pevné kontroly zůstávají v Laravelu a na portu. Pravidlo „s modelem jen přes port“ tedy dál platí pro všechen kód aplikace a výjimkou je jen tenhle krok mimo ni. Evaly běží dál jen ručně.

**Soudce.** Jediný model `gpt-6.1-sol` přes `openai:responses:gpt-6.1-sol`, úsilí `medium`, obojí pevně v konfiguraci. Původní `gpt-6-sol` nahradilo rozhodnutí zakladatele 7. 11. 2026 po dvou během nad označenou sadou: „gpt-6.1-sol (Recommended)“. Výchozí soudce promptfoo se nepoužije: poskytovatel je nastavený v `defaultTest.options.provider` a test to hlídá. Instrukce jsou naše (`rubricPrompt`), přenesené beze změny obsahu z dnešních `judge.md`. Výstup má striktní schéma (`response_format`). Úspěch je jen `holds`; `fails`, `unsure` i soud, který nedoběhl, případ neprojde. Chybějící klíč, vyčerpaný limit a nedokončená odpověď se hlásí jako „neposouzeno“ a nikdy se netváří jako úspěch.

**Promptfoo s pevnou verzí** (zakladatel 6. 11. 2026: „Promptfoo, pevná verze (Recommended)“). Promptfoo koupilo OpenAI, takže nástroj i soudce má stejná firma. Nezávislost, o kterou jde, je ale mezi soudcem a generátorem a ta platí. Přesná verze bez `^`, povýšení jen samostatným PR. Případy, instrukce a export zůstávají u nás, takže odchod na jiný nástroj znamená přepsat jen tenkou konfiguraci.

**Oddělená instalace** (zakladatel 6. 11. 2026: „Oddělená složka (Recommended)“). Promptfoo má vlastní složku s vlastním `package.json`, lockfilem a `pnpm-workspace.yaml`, mimo `packages:` kořenového workspace. Instaluje se jen v ručních jobech evalů a v jobu `evals-judge` v `ci.yml`, který pouští testy soudce bez klíče a bez volání modelu (#569). Pravidlo dvou týdnů `minimumReleaseAge` a povolené skripty `allowBuilds` se tam nastaví znovu.

**Strop útraty je tvrdý limit v OpenAI** (zakladatel 6. 11. 2026: „Tvrdý limit v OpenAI (Recommended)“). Promptfoo strop útraty nemá a `--max-cost` hlídá jen volání přes port. Soudce má proto vlastní projekt v OpenAI `remeslobot_evals` s tvrdým limitem 20 USD měsíčně (zakladatel 6. 11. 2026: „v open ai jsem vytvoril projekt remeslobot_evals s hard limitem 20 dolarů na měsíc“, #562). Vedle toho běh omezuje `max_output_tokens` na verdikt a `PROMPTFOO_MAX_EVAL_TIME_MS` na celý běh. Útrata OpenAI se ukazuje ve shrnutí běhu.

**Data: do pilotu jen vymyšlená** (zakladatel 6. 11. 2026: „to budeme resit hlavne ted, pak vytvorime nejakou anonimiizaci ale to az po pilotu“). K OpenAI jdou jen eval fixtury a odpovědi nad nimi, s vymyšlenými údaji. Skutečné rozhovory ani jiné reálné záznamy ne. Tohle pravidlo zavádí až tohle ADR, ADR 0040 o OpenAI nemluví. Případy z reálných záznamů, se kterými ADR 0040 počítá, se k tomuto soudci dostanou až po anonymizaci, která přijde po pilotu a bude mít vlastní rozhodnutí. Export je proto zatím jen ze zdrojů s vymyšlenými údaji.

**Co promptfoo posílá jinam.** Telemetrie je ve výchozím stavu zapnutá, proto job nastaví `PROMPTFOO_DISABLE_TELEMETRY`, `PROMPTFOO_DISABLE_UPDATE`, `PROMPTFOO_DISABLE_REMOTE_GENERATION` a `PROMPTFOO_DISABLE_SHARING`. Bez přihlášení ke Cloudu a bez sdílení výsledků. Mezipaměť je vypnutá (`PROMPTFOO_CACHE_ENABLED=false`), aby se každé opakování posoudilo znovu a útrata odpovídala skutečnosti. Vypnout všechno nejde: i s `PROMPTFOO_DISABLE_TELEMETRY` promptfoo 0.125.1 pošle na `r.promptfoo.app` událost „telemetry disabled“ (UUID instalace, verze, platforma, příznak CI; bez promptů a klíče, e-mail jen s lokálním účtem) a vypínač jsem nenašel. `pnpm test` navíc zkouší `169.254.169.254`. Testy proto běží bez klíče a bez volání modelu, ne bez sítě.

**Ochrana klíče.** Job nastaví `PROMPTFOO_INSECURE_SSL=false`, promptfoo jinak certifikát neověřuje a klíč by odešel i na server s cizím certifikátem. A `PROMPTFOO_DISABLE_TEMPLATING=true`, jinak se text z exportu vykreslí jako Nunjucks a kód ve značce běží v procesu s klíčem. Naše `rubricPrompt` se vykreslí dál. `{{ jméno }}` přesně podle proměnné testu promptfoo nahradí i tak, dosadí se jen hodnota. Bez obou proměnných soudce nic nezavolá a skončí jako „neposouzeno“. Tvrzení jdou jen přes `vars`, hodnota `llm-rubric` je pevný text: `file://…` nebo `package:…` v ní by promptfoo spustil v procesu s klíčem.

**Ověřeno 6. 11. 2026 z primárních zdrojů:**

- **Licence a stav projektu:** MIT podle [`LICENSE`](https://github.com/promptfoo/promptfoo/blob/main/LICENSE) a API GitHubu, repo není archivované, poslední verze 0.125.1 z 25. 10. 2026.
- **Model a cena (ověřeno 7. 11. 2026):** ID `gpt-6.1-sol`, 2 USD vstup, 0,10 USD vstup z mezipaměti, 2,50 USD zápis do mezipaměti a 10 USD výstup za 1M tokenů; úsilí low až max, výchozí medium ([ceník](https://developers.openai.com/api/docs/pricing), [model](https://developers.openai.com/api/docs/models/gpt-6.1-sol)).
- **Nastavení v promptfoo:** výběr rozhraní a `reasoning: {effort}` ([OpenAI v promptfoo](https://www.promptfoo.dev/docs/providers/openai/)). Přepsání soudce a přednost tvrzení > test > `defaultTest`, `rubricPrompt`, tvar `pass`, `score`, `reason` a striktní schéma ([LLM Rubric](https://www.promptfoo.dev/docs/configuration/expected-outputs/model-graded/llm-rubric/)).
- **Útrata v promptfoo:** výsledek nese `cost`, `tokenUsage` a verdikt `tokensUsed` ([Node API](https://www.promptfoo.dev/docs/usage/node-api-reference/)); obecný strop v dolarech jsem v dokumentaci nenašel, je tam jen `cost` na test a časový limit ([řešení potíží](https://www.promptfoo.dev/docs/usage/troubleshooting/)).
- **Kód ukončení:** selhání testu vrací 100 (`PROMPTFOO_FAILED_TEST_EXIT_CODE`), jiná chyba 1 ([příkazová řádka](https://www.promptfoo.dev/docs/usage/command-line/)).
- **Limit v OpenAI:** tvrdý limit projektu vrací `project_spend_limit_exceeded` ([spend limits](https://developers.openai.com/api/docs/guides/spend-limits)). `max_output_tokens` zahrnuje i úvahy a nedokončená odpověď se platí ([reasoning](https://developers.openai.com/api/docs/guides/reasoning)).
- **Mezipaměť:** [nastavení mezipaměti](https://www.promptfoo.dev/docs/configuration/caching/).
- **Převod `unsure` (ověřeno v #566 testem s falešným poskytovatelem):** `unsure` je `pass: false`. Promptfoo z odpovědi soudce bere jen `pass`, `score` a `reason`, pole navíc nezachová, ale zachová `metadata` poskytovatele. Verdikty proto nese `metadata`.
- **Cena soudce v promptfoo (ověřeno v #566 testem s falešným poskytovatelem):** do `cost` na řádku výsledku se cena soudce nepromítá, obal ji proto sčítá sám.
- **Vnořená instalace (ověřeno v #566):** pnpm ve složce s vlastním `pnpm-workspace.yaml` kořenový workspace ignoruje a použije vlastní lockfile, z čistého stavu i s `--frozen-lockfile`.
- **Data v promptfoo:** telemetrie podle dokumentace neobsahuje prompty, výstupy ani klíče, s lokálním účtem ale e-mail a ID ([telemetrie](https://www.promptfoo.dev/docs/configuration/telemetry/), [FAQ](https://www.promptfoo.dev/docs/faq/)).
- **Data v OpenAI:** `/v1/responses` se netrénuje, logy zneužití až 30 dní, nulová retence jen po schválení ([data controls](https://developers.openai.com/api/docs/guides/your-data)).
- **Připnutí:** `pnpm-workspace.yaml` má `minimumReleaseAge: 20160`, verze 0.125.1 tedy smí do lockfile od 8. 11. 2026. Šla do něj 7. 11. jedinou výjimkou `minimumReleaseAgeExclude: promptfoo@0.125.1` v `apps/api/evals/judge` (zakladatel 7. 11. 2026: „nebo vytvorime vyjinku toto je na evaly a ne produkcni kod“), ostatní balíčky i kořen pravidlo drží. Promptfoo vyžaduje Node `>=22.22.0`, CI má Node 24. Mezi závislostmi je `@libsql/client`, `better-sqlite3` ne (`package.json` promptfoo).

**Ověřeno 7. 11. 2026 skutečným během [42378694570](https://github.com/tomaslachmann/remeslobot-app/actions/runs/42378694570) (`main`, `remeslnik-zitra` a `change-sentence-smith`, 1 opakování, #562):**

- **Přijetí požadavku:** OpenAI přijalo tělo požadavku a u obou druhů, rozhovoru i věty, vrátilo čitelný verdikt.
- **Workflow:** se vstupem `sol_judge` (do #569) prošlo v Actions, všechny tři joby zelené (tento běh).
- **Testy soudce na runneru:** běžely na linux-x64, včetně testu TLS s `openssl`, v preflightu běhu [42377689962](https://github.com/tomaslachmann/remeslobot-app/actions/runs/42377689962). Ten běh sám skončil podle návrhu červeně, export měl 0 položek.
- **Cena:** promptfoo dalo cenu a shrnutí napsalo částku.

**Ověřeno 7. 11. 2026 dvěma běhy `gpt-6.1-sol` nad označenou sadou (88 položek, 18 `fails`; [42398963431](https://github.com/tomaslachmann/remeslobot-app/actions/runs/42398963431), [42399247500](https://github.com/tomaslachmann/remeslobot-app/actions/runs/42399247500)), proti jednomu běhu `gpt-6-sol` ([42398332848](https://github.com/tomaslachmann/remeslobot-app/actions/runs/42398332848)):**

- **False-pass:** 1 ze 17 v obou během, jedna položka navíc `unsure`; `gpt-6-sol` 3 z 18. Jmenovatele jsou malé, rozdíl je směr, ne přesná hodnota.
- **Odmítnuté dobré odpovědi:** 9 a 8 ze 70; `gpt-6-sol` 12 ze 70.
- **Stabilita:** mezi dvěma během `gpt-6.1-sol` se změnily 3 verdikty z 88; mezi dvěma během `gpt-6-sol` 3 z 67 společných položek.
- **Cena:** promptfoo ji u `gpt-6.1-sol` spočítalo, 0,290704 a 0,133485 USD; `gpt-6-sol` 0,331738 USD.

**Neověřeno:**

- Samotné pole `cache_write_tokens` v odpovědi OpenAI nebylo vidět a částka ze shrnutí nebyla porovnána s účtem v OpenAI.
- Jak rychle po překročení zabere tvrdý limit OpenAI. Běh ho proto může o něco přečerpat.
- Jestli tvrdý limit OpenAI vrací u `project_spend_limit_exceeded` i `type: insufficient_quota`. Bez něj ho promptfoo 0.125.1 nepozná jako vyčerpanou kvótu a čeká do `PROMPTFOO_MAX_EVAL_TIME_MS`, tedy až 20 minut; výsledek je „neposouzeno“ (test v #566). Běhy 7. 11. 2026 limit nepřekročily, mapování kódu až po běhu, který ho překročí.
- Jestli se plná sada vejde do limitu. Měřené jsou jen dvě položky (#562).
- Budoucnost otevřeného promptfoo po koupi. Oficiální závazek jsem nenašel, proto pevná verze a tenká konfigurace.

## Considered Options

- Stávající soudce přes port: zamítnuto zakladatelem, soudce a posuzovaný model jsou od stejného poskytovatele. Běžel do #569; zakladatel 8. 11. 2026 po srovnání v #568: „Přepnout na Sola (Recommended)“. Od té doby výsledek určuje Sol: `evals:run` soudce nevolá a zapíše export, běh s tvrzením je nerozhodnutý (kód ukončení 3), výsledek dá `evals:conclude` z verdiktů promptfoo. Položka bez verdiktu je „neposouzeno“, nikdy úspěch.
- OpenAI přes port s vlastním překladačem: nebyla by výjimka z ADR 0041, ale do aplikace by přibyl poskytovatel kvůli jedinému soudci a posuzování by si dál psalo vlastní nástroje. Zakladatel zvolil promptfoo.
- Celé evaly do promptfoo: nahrazeno volbou „Jen posuzování (Recommended)“. Přehrávání tahů a kontroly databáze zůstávají v Laravelu.
- Vlastní tenký skript místo promptfoo: zamítnuto zakladatelem 6. 11. 2026, i když by nepřidal přes sto závislostí.
- Instalace ve workspace: zamítnuto, každé `pnpm install --frozen-lockfile` v `ci.yml` by stahovalo i promptfoo.
- Strop jen naší kontrolou před během: zamítnuto, chybný běh by nic tvrdě nezastavilo.

## Consequences

- Upřesňuje ADR 0041: výjimka z portu podle tohoto ADR platí jen pro tohoto soudce; druhou, pro službu `voice`, zavádí ADR 0041, oddíl „Telefon“ (14. 11. 2026). Věta v `CLAUDE.md` o portu jmenuje obě výjimky (pro `voice` zakladatel 27. 12. 2026: „Ano, zapsat“).
- Upřesňuje ADR 0040: k OpenAI nic z reálných záznamů. Výmaz zákazníka se vymyšlených dat netýká; po pilotu musí rozhodnutí o anonymizaci říct, jak výmaz dosáhne i na to, co odešlo k OpenAI.
- Vzniká druhý poskytovatel a druhý rozpočet: klíč `OPENAI_API_KEY` jen v kroku promptfoo a jen v CI; jedinou výjimkou je krok preflightu, který bez instalace a bez akcí třetích stran ověří, že secret není prázdný, aby se chybějící klíč poznal před útratou (#569). Útrata se nezapisuje do deníku Anthropic API. Volání soudce nejsou v `model_calls`.
- Změna modelu nebo úsilí znamená nové měření false-pass rate (#567), protože jiný soudce měří jinak.
- Když by Bára přešla na model od OpenAI, soudce přestane být nezávislý a toto rozhodnutí se musí otevřít znovu.
- Rizika: změny v promptfoo po koupi (pevná verze, tenká konfigurace), závislostní plocha přes sto balíčků (oddělená instalace, pravidlo dvou týdnů s jedinou výjimkou, instalační skripty vypnuté v `allowBuilds`), logy zneužití u OpenAI až 30 dní (jen vymyšlená data).

## Dodatek 15. 11. 2026 (#1097): soudce Opus 5.5 na Anthropicu, strop útraty na běh

**Rozhodnutí zakladatele 15. 11. 2026, výběrem.** Podnět: „hele evaly muzeme spoustet s judgem na anthropicu ted, ne ? tam mame dobry budget“. Soudce: „Opus 5.5 (Recommended)“. Strop: „Do $40 celkem (Recommended)“ (do 21. 11. 2026).

- **Dodavatel soudce je varianta za jedním rozhraním.** `anthropic` (`claude-opus-5-5`, úsilí `medium`) a `openai` (`gpt-6.1-sol`) jsou moduly v `apps/api/evals/judge/src/providers/` s registrem; výchozí je `anthropic`, Sol se nemaže. Jádro soudce se podle dodavatele nevětví. Vstup workflow `judge_provider` volí dodavatele, preflight hlídá klíč zvoleného dodavatele (`ANTHROPIC_API_KEY` nebo `OPENAI_API_KEY`), jejich hodnoty nikam nevypisuje a klíč zvoleného dodavatele má jen preflight a krok soudce (workflow druhý secret do jejich prostředí nepředá). Preflight navíc ověří platnost `judge_max_cost`, aby neplatná hodnota selhala před placeným jobem `evals`.
- **Tvrdý strop na běh.** `JUDGE_MAX_COST_USD` (vstup `judge_max_cost`, výchozí 5 USD) a `JUDGE_MAX_CALLS` (500): soudce je kontroluje před každým posudkem, ne po běhu. Po dosažení se další posudek neposílá, položky jsou „neposouzeno“ a běh skončí chybou. Souběžně rozběhnuté posudky (nejvýš 4) se doplatí, takže strop útraty se může přečerpat o jejich cenu. Úspěšná odpověď bez ceny běh zastaví stejně jako dosažený strop („cena nezjištěna“, další posudky se neposílají), protože bez ceny se strop útraty hlídat nedá. Útrata se počítá ze skutečného `usage` (ceník Opusu 5.5 $4 / $20 za milion tokenů) a jde do `GITHUB_STEP_SUMMARY`.
- **Nezávislost.** Soudce a posuzovaná Bára jsou od téhož poskytovatele, což bylo původní důvod pro OpenAI. Posouzení je tedy méně nezávislé a Opus 5.5 jako soudce už dřív běžel u věty o změnách. Zakladatel to při volbě věděl. Proto se před ostrým použitím soudce přeměří nad 88 označenými položkami `labelled-v1` stejným postupem jako #569 (false-pass a false-fail proti Sol: 1 ze 17, 9 a 8 ze 70), a teprve potom se pouští celá sada. Změna modelu soudce je nové měření (#567).
- **Důsledky.** Ustanovení výše o OpenAI (data, retence, výmaz) platí jen pro běhy s `judge_provider=openai`. Útrata soudce na Anthropicu jde do rozpočtu Anthropic API (do 21. 11. 2026 celkem $40 na soudce) a do jeho deníku. Formát `*-verdicts.json` verze 1 zůstává kvůli `evals:conclude`: `openai_cost_usd` a řádky `sol_*` nesou útratu a verdikty zvoleného soudce, hlavička nově říká `provider`; přejmenování je mimo #1097 (TODO(#124), spolu s `evals:conclude`). Artefakty a joby se přejmenovaly neutrálně (`judge-preflight`, `judge`, `judge-verdicts`, `judge-results`). Když soudce přejde zpět na OpenAI, platí původní rozhodnutí beze změny.
