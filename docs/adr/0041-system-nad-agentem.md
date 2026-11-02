---
status: accepted
---

# Systém nad agentem: jazyku rozumí model, o tom, co odejde ven, rozhoduje kód

Parťák je jeden **tah** (`App\Domain\Assistant`): vlastní tenká smyčka v Laravelu nad portem `App\Domain\Ai\Model`, bez agentního frameworku. Kanál je jen **režim** (`tradesman`, `customer`, `phone`, `watcher` s podrežimem `background`, `dictation`): jiný seznam nástrojů, model, rozpočet a krátký blok instrukcí za sdíleným prefixem promptu. Porozumění jazyku dělá model; kód nemá parser češtiny, regex ani slovník nad textem uživatele. Deterministický kód je jen tam, kde model rozhodovat nesmí: peníze, ztuhlé sloty (ADR 0042), pevné hranice a to, co odejde zákazníkovi. Podrobnosti, tabulky a testy jsou v návrhu `docs/fable/system-nad-agentem.md` (dál „návrh“); toto ADR je normativní.

**Agent chce, kód rozhodne.** Model volá nástroje. **Brána nástrojů** (`ToolGate`) každé volání převede na „proveď“, „udělej návrh“, nebo „odmítni“ podle režimu, scénáře, samostatnosti pro druh práce a rozsah a pevných hranic (návrh §1.4). Třída rizika nástroje se nepíše ručně, odvozuje se z typu akce: `RequiresSignature` je peněžní nebo nevratná akce, statický marker `ForbiddenForAssistant` (nebo `HardLimit::forbids()`) akci z režimů zákazníka vyřadí úplně. Nástroj je jen čtecí dotaz, nebo doménová akce přes `Actions::run` s aktérem parťáka, kde dál platí pevné hranice, podpis zařízení a idempotence (ADR 0035). Výsledek nástroje je pro model vždy instruktivní text, i při odmítnutí. **Návrh je odložený příkaz:** nástroj `propose_*` návrh uloží a tah pokračuje; schválení je samostatná událost, kterou provede deterministický exekutor. Tah nikdy nečeká na člověka.

**Ven jen tvrzení nebo šablona.** V každém režimu, kde text odchází zákazníkovi (`customer`, `phone`, `watcher`), vede ven jen nástroj `reply_customer` se strukturovanými **tvrzeními**, nebo **šablona zprávy** z kódu bez modelu. Tvrzení kód ověří proti scénáři (položka ceníku, volný čas, termín, faktura, nabídka, téma, předání) nebo proti diktátu řemeslníka (`tradesman_said`, jen v režimu `tradesman` a vždy ke schválení). Částky, časy a údaje dokladů do textu doplní kód i s předložkou, v telefonu v mluvené podobě; model je nevypisuje. Text modelu mimo nástroj kód zahodí. Volný text, který kód ověřit nemůže, posoudí před předáním **kontrolní volání modelu** se strict výstupem; při nálezu má model jeden další pokus, pak nastoupí záloha. Zákazníkovi se nestreamují tokeny: výloha ukazuje „píše…“ a dostane celou zprávu po kontrole, telefon dostane celé `reply_customer` po kontrole a do té doby hlasová vrstva přehraje přemosťovací frázi z cache (ADR 0036).

**Invariant odchozí zprávy.** Tah předá modulu odchozích zpráv nejvýš tolik zpráv, kolik říká tabulka; úplnou tabulku se zálohami a testy má návrh §1.3.

| Režim | Zpráv za tah | Když kontrola neprojde ani napodruhé |
|---|---|---|
| `customer`, `phone` | právě 1 | šablona předání a otázka řemeslníkovi; v hovoru navíc `control = take_message` |
| `watcher` s akcí „napiš zákazníkovi“ | nejvýš 1 | šablona pravidla, nebo jen otázka řemeslníkovi; nikdy šablona předání |
| `tradesman`, `watcher:background`, `dictation` | 0 | jen otázka řemeslníkovi; zákazníkovi nejvýš návrh |

- **Zprávou není** návrh ke schválení, otázka řemeslníkovi ani text modelu mimo nástroj. Schválený návrh předá dál exekutor jako novou zprávu s původem určeným už při vzniku návrhu.
- **Samostatnost `ask` a režim „mluvím jen já“:** zákazník dostane šablonu předání a `reply_customer` jde řemeslníkovi jako návrh; jen v hovoru v režimu „mluvím jen já“ kód navíc nastaví `control = take_message`.
- **Pole `control`** od modelu platí jen s `reply_customer`, které kontrolou prošlo.
- **Bez `reply_customer`** udělá kód jedno volání s výstupním schématem `reply_customer`; teprve pak záloha.
- **Výjimka po denním stropu 40 tahů na zákazníka** (počítají se jen tahy `customer` a `phone` spuštěné zákazníkem, hovor jako jeden tah; stropy jsou v navrženém ADR 0030): model se nevolá, první podnět dne dostane šablonu předání, další žádnou zprávu; v hovoru šablona předání a `control = take_message`.

**Tiché hodiny a strop zpráv** (ADR 0033) drží jen zprávy, které parťák zahajuje sám (`initiated_by = assistant`: Hlídač, urgence, připomínky). Odpověď v otevřeném rozhovoru (`reply`) ve výloze a v hovoru odejde i mimo 8–18 a do stropu se nepočítá, stejně jako zpráva na pokyn řemeslníka (`tradesman`). Strop jsou 3 zahájené zprávy témuž zákazníkovi za den. Okno na vrácení mají jen mail a SMS; živý chat a hovor ho nemají.

**Tahy, obnova a idempotence.** Tah a jeho kroky jsou v Postgresu (`assistant_turns`, `assistant_turn_steps`). Odpověď modelu se uloží jako krok s odkazem na záznam volání dřív, než se provede první nástroj; když se záznam zapsat nepovede, volání selže a tah se opakuje. Obnovený job pokračuje z posledního uloženého kroku, model znovu nevolá, nástroje s výsledkem přeskočí a rozhodnutí brány bere z uloženého kroku. Klíče idempotence jsou odvozené, nezávislé na providerovi:

| Klíč | Pro co |
|---|---|
| `turn:{turn_id}:{krok}:{index}` | volání nástroje (číslo kroku odpovědi modelu, pořadí volání v ní) a návrh z něj |
| `turn:{turn_id}:final` | text převedený na `reply_customer` bez volání nástroje |
| `call:{call_id}:message` | vzkaz z hovoru, nejvýš jeden na hovor |
| `call:{call_id}:handoff` | otázka řemeslníkovi z předání v hovoru, nejvýš jedna na hovor |

`Actions::run` při stejném klíči vrátí uložený výsledek. `tool_call_id` od providera jen páruje výsledek s voláním. Na jeden subjekt běží nejvýš jeden tah; tah vezme všechny nezodpovězené zprávy subjektu a na konci zkontroluje, jestli nepřišla další. V hovoru je nejvýš jeden tah v letu.

**Port nezávislý na providerovi (K1).** S modelem se mluví jen přes `App\Domain\Ai`. Doménové typy a záznamy volání (`model_calls`) mají vlastní kanonický formát s `format_version` a jeden kodek, který slouží záznamu, obnově tahu i exportu do eval sady. Tvar API skládají jen překladače (Anthropic Messages, OpenAI Responses, později Chat Completions), oddělené od transportu; architektonický test hlídá, že klíče providera jsou jen v jejich adresářích. `StopReason` a stream událostí jsou doménové. Záznam volání vrací id; pro tah je zápis povinný, pro ostatní účely zůstává best-effort. Strict schémata se píší v průniku omezení providerů: žádný volitelný parametr, nullable pole jako union, rozpočet na request nejvýš 12 strict nástrojů a 10 union parametrů; odpověď se vždy validuje i lokálně (návrh §1.7). Volbu modelu řeší navržený ADR 0026.

**Bezpečnost.** Obsah od zákazníků vstupuje do modelu jen jako výsledek nástroje v obalu se zdrojem. Mail, SMS a sdílení projdou karanténní extrakcí do strict schématu s `injection_suspected`; výloha a telefon karanténu sériově nemají (latence) a chrání je allowlist nástrojů bez peněz a kontrola tvrzení. Příjemci, částky a identifikátory jsou vždy z databáze, nikdy z textu. V režimech zákazníka parťák nezapisuje paměť sám, jen návrh „od zákazníka“ (návrh §4–5).

**Zbytkové riziko.** Kontrolní model může tvrzení bez opory přehlédnout a zákazník ho uslyší nebo přečte. Přijímáme to, protože: eval sada tvrzení a red-team injekcí běží v CI; každá zpráva je stopa v deníku; mail a SMS mají okno na vrácení; a závazek (vystavený doklad, schválená nabídka, potvrzený termín) vzniká jen akcí řemeslníka. Co zákazník od parťáka uslyší bez opory, je omyl opravitelný kompenzační zprávou, ne závazek.

## Considered Options

- Agentní framework (`laravel/ai` agenti, konverzační tabulky balíčku): zamítnuto, stav tahu musí být v našich tabulkách pod RLS a schválení řeší vlastní agregát návrhu.
- Volný text zákazníkovi ověřený kódem (regex na částky a data): zamítnuto, je to parser češtiny.
- Streamovat zákazníkovi tokeny a opravit text dodatečně: zamítnuto, vyslovené nejde vzít zpět.
- Registr nástrojů ve tvaru MCP (navržený ADR 0028): zamítnuto uvnitř monolitu; vystavení nástrojů cizím klientům je po pilotu nové rozhodnutí.
- Port a `model_calls` ve tvaru Messages API: zamítnuto (K1), přechod na jiného providera by přepsal obnovu tahů, historii i eval.

## Consequences

- Upřesňuje ADR 0007 a 0033: tiché hodiny a strop zpráv platí jen pro zprávy zahájené parťákem. ADR 0035 dostává moduly `Assistant` a `Crystallization`.
- Přijímá navržený ADR 0031 v podobě návrhu §5: karanténa jen u mailu, SMS a sdílení; místo allowlistu podle zdroje karty allowlist podle režimu, tvrzení a brána. Navržený ADR 0028 se nepřijímá.
- Nový nástroj má režimy, odvozenou třídu rizika a případ v eval sadě; změna promptu, nástroje nebo schématu potřebuje zelený eval (navržený ADR 0030).
- Sada nástrojů a prompt jsou jedna verze (`agent_version`), kterou nese i uložený návrh.
