---
status: accepted
---

# Systém nad agentem: jazyku rozumí model, o tom, co odejde ven, rozhoduje kód

Jádro parťáka je **tah** (`App\Domain\Assistant`): vlastní tenká smyčka v Laravelu nad portem `App\Domain\Ai\Model`, bez agentního frameworku. Kanál určuje **režim** (`tradesman`, `customer`, `phone`, `watcher` s podrežimem `background`, `dictation`): jiný seznam nástrojů, model, rozpočet a krátký blok instrukcí za sdíleným prefixem promptu. Porozumění jazyku dělá model; kód nemá parser češtiny, regex ani slovník nad přirozeným jazykem; výjimkou jsou strukturované identifikátory (telefonní číslo v E.164, e-mail, IČO). Deterministický kód je jen tam, kde model rozhodovat nesmí: peníze, ztuhlé sloty (ADR 0042), pevné hranice a to, co odejde zákazníkovi. Toto ADR stanoví pravidla; tabulky, schémata a testy jsou v návrhu `docs/fable/system-nad-agentem.md` (dál „návrh“).

**Model chce, kód rozhodne.** Model volá nástroje. **Brána nástrojů** každé volání převede na „proveď“, „udělej návrh“, nebo „odmítni“ podle režimu, scénáře, samostatnosti pro druh práce a rozsah a pevných hranic (návrh §1.4). Třída rizika nástroje se nepíše ručně, odvozuje se z typu akce: akce s podpisem zařízení je peněžní nebo nevratná, akce zakázaná parťákovi v režimech zákazníka vůbec není (návrh §2.1). Nástroj je jen čtecí dotaz, nebo doménová akce přes `Actions::run` s aktérem parťáka, kde dál platí pevné hranice, podpis zařízení a idempotence (ADR 0035). Výsledek nástroje je pro model vždy instruktivní text, i při odmítnutí. **Návrh je odložený příkaz:** nástroj návrh uloží a tah pokračuje; schválení je samostatná událost, kterou provede deterministický exekutor. Tah nikdy nečeká na člověka.

**Ven jen tvrzení nebo šablona.** V každém režimu, kde text odchází zákazníkovi (`customer`, `phone`, `watcher`), vede ven jen nástroj `reply_customer` se strukturovanými **tvrzeními**, nebo **šablona zprávy** z kódu bez modelu. Tvrzení kód ověří proti scénáři (položka ceníku, volný čas, termín, faktura, nabídka, téma, předání) nebo proti diktátu řemeslníka (`tradesman_said`, jen v režimu `tradesman` a vždy ke schválení). Částky, časy a údaje dokladů do textu doplní kód; model je nevypisuje. Text modelu mimo nástroj kód zahodí. Volný text, který kód ověřit nemůže, posoudí před předáním **kontrolní volání modelu**; při nálezu má model jeden další pokus, pak nastoupí záloha. Zákazníkovi se nestreamují tokeny: výloha ukazuje „píše…“ a dostane celou zprávu po kontrole; telefon podle ADR 0036.

**Invariant odchozí zprávy.** Každý tah předá modulu odchozích zpráv přesně tolik zpráv, kolik pro jeho režim a adresáta stanoví tabulka v návrhu §1.3, včetně záloh a výjimky. Pravidla:

- V `customer` a `phone` právě jedna zpráva za tah; když kontrola neprojde ani napodruhé, zákazník dostane šablonu předání a řemeslník otázku. Ve `watcher` s akcí „napiš zákazníkovi“ nejvýš jedna a nikdy šablona předání. V `tradesman`, `watcher` s podrežimem `background` a `dictation` žádná; zákazníkovi nejvýš návrh.
- **Zprávou není** návrh ke schválení, otázka řemeslníkovi ani text modelu mimo nástroj. Schválený návrh předá dál exekutor jako novou zprávu s původem určeným už při vzniku návrhu.
- **Samostatnost `ask` a režim „mluvím jen já“** v `customer` a `phone`: zákazník dostane šablonu předání a `reply_customer` jde řemeslníkovi jako návrh; co se přitom děje v hovoru a kam odejde schválená odpověď z hovoru, určuje ADR 0036. Ve `watcher` jde `reply_customer` při `ask` jen jako návrh a zákazník nedostane nic.
- **Bez `reply_customer`** udělá kód jedno volání s výstupním schématem `reply_customer`; teprve pak záloha.
- **Po denním stropu tahů na zákazníka** (níže) se model nevolá: první podnět dne dostane šablonu předání, další žádnou zprávu; v hovoru vždy šablona předání a vzkaz (ADR 0036).

**Tiché hodiny a strop zpráv** (ADR 0033) drží jen zprávy, které parťák zahajuje sám (`initiated_by = assistant`: Hlídač, urgence, připomínky). Odpověď zákazníkovi, který napsal nebo volá první (`reply`), odejde hned v kterémkoli kanálu, i mailem a SMS, i mimo 8–18, a do stropu se nepočítá; stejně zpráva na pokyn řemeslníka (`tradesman`). Strop jsou 3 zahájené zprávy témuž zákazníkovi za den. Vedle něj platí **denní strop 40 tahů na zákazníka**: počítají se jen tahy `customer` a `phone` spuštěné zákazníkem a celý hovor je jeden tah. Okno na vrácení (ADR 0038) mají jen mail a SMS, i u odpovědi; výloha a hovor ho nemají.

**Tahy, obnova a idempotence.** Tah a jeho kroky jsou v Postgresu (`assistant_turns`, `assistant_turn_steps`). Odpověď modelu se uloží jako krok s odkazem na záznam volání dřív, než se provede první nástroj (zápis záznamu je pro tah povinný, ADR 0035). Obnovený job pokračuje z poslední uložené odpovědi: nástroje s výsledkem přeskočí, chybějící provede a rozhodnutí brány nástrojů bere z uloženého kroku; model se znovu nevolá, dokud nejsou hotové všechny nástroje uložené odpovědi. Klíč idempotence nástroje i návrhu z něj je odvozený `turn:{turn_id}:{krok}:{index}` (číslo kroku odpovědi modelu a pořadí volání v ní), text převedený na `reply_customer` bez volání nástroje má `turn:{turn_id}:final`; klíče hovoru určuje ADR 0036. `Actions::run` při stejném klíči vrátí uložený výsledek. `tool_call_id` od providera jen páruje výsledek s voláním. Asynchronní tah (zpráva zákazníka, událost Hlídače, rozhovor s řemeslníkem) běží jako job s `WithoutOverlapping` a na jeden subjekt běží nejvýš jeden; vezme všechny nezodpovězené zprávy subjektu a na konci zkontroluje, jestli nepřišla další. Tahy hovoru řadí zámek na `call_id` (ADR 0036), okna diktátu sériové zpracování podle `seq` (ADR 0042).

**Port nezávislý na providerovi** (rozhodnutí zakladatele 2. 11. 2026). S modelem se mluví jen přes `App\Domain\Ai`. Doménové typy a záznamy volání (`model_calls`) mají vlastní kanonický formát s verzí a jeden kodek, který slouží záznamu, obnově tahu i exportu do eval sady. Tvar API skládají jen překladače, oddělené od transportu; architektonický test hlídá, že klíče providera jsou jen v jejich adresářích. Důvody zastavení a události streamu jsou doménové. Strict schémata se píší v průniku omezení providerů a odpověď se vždy validuje i lokálně (návrh §1.7, #102, #103). Volbu modelu řeší navržený ADR 0026.

**Bezpečnost.** Obsah od zákazníků vstupuje do modelu jen jako výsledek nástroje v obalu se zdrojem. Karanténa je brána před tahem jen u mailu, SMS a sdílení; výloha a telefon ji sériově nemají (latence) a chrání je allowlist nástrojů bez peněz a kontrola tvrzení. Nad přepisem hovoru běží karanténa jen pro obsah vzkazu (ADR 0036). Příjemci, částky a identifikátory jsou vždy z databáze, nikdy z textu. V režimech zákazníka parťák nezapisuje paměť sám, jen návrh „od zákazníka“ (návrh §4–5).

**Zbytkové riziko.** Kontrolní model může tvrzení bez opory přehlédnout a zákazník ho uslyší nebo přečte. Přijímáme to, protože: eval sada tvrzení a red-team injekcí běží v CI; každá zpráva je stopa v deníku; mail a SMS mají okno na vrácení; a závazek (vystavený doklad, schválená nabídka, potvrzený termín) vzniká jen akcí řemeslníka. Co zákazník od parťáka uslyší bez opory, je omyl opravitelný kompenzační zprávou, ne závazek.

**Upřesnění z implementace (#31).** Návrh nese klíč `turn:{turn_id}:{krok}:{index}` (unikátní ve firmě), `turn_id`, `tool_call_id` a `agent_version`; vzniká přes `Proposals::raise` a stejný klíč je klíčem příkazu, takže obnovený tah druhý návrh nezaloží. Druhy návrhů, navazující kroky, odložené příkazy a subjekty jsou moduly v registrech a jádro se podle nich nevětví. Odpověď zákazníkovi ke schválení je odložený příkaz `customer_reply`, jehož vstup obsahuje `initiated_by` určené při vzniku návrhu; je tedy pod otiskem obsahu a exekutor ho předá odchozí zprávě (#36) beze změny. Deník (`assistant_steps`) zapisuje jen `Steps::record`.

## Considered Options

- Agentní framework (`laravel/ai` agenti, konverzační tabulky balíčku): zamítnuto, stav tahu musí být v našich tabulkách pod RLS a schválení řeší vlastní agregát návrhu.
- Volný text zákazníkovi ověřený kódem (regex na částky a data): zamítnuto, je to parser češtiny.
- Streamovat zákazníkovi tokeny a opravit text dodatečně: zamítnuto, vyslovené nejde vzít zpět.
- Registr nástrojů ve tvaru MCP (navržený ADR 0028): zamítnuto uvnitř monolitu; vystavení nástrojů cizím klientům je po pilotu nové rozhodnutí.
- Port a `model_calls` ve tvaru Messages API: zamítnuto (rozhodnutí zakladatele 2. 11. 2026), přechod na jiného providera by přepsal obnovu tahů, historii i eval.

## Consequences

- Upřesňuje ADR 0007, 0033 a 0038: tiché hodiny a strop zpráv platí jen pro zprávy zahájené parťákem, okno na vrácení jen pro mail a SMS. ADR 0035 dostává moduly `Assistant` a `Crystallization`.
- Přijímá část navrženého ADR 0031 v podobě návrhu §5: karanténa jen u mailu, SMS a sdílení; místo allowlistu podle zdroje karty allowlist podle režimu, tvrzení a brána nástrojů. Navržený ADR 0028 se nepřijímá.
- Nový nástroj má režimy, odvozenou třídu rizika a případ v eval sadě; změna promptu, nástroje nebo schématu potřebuje zelený eval (navržený ADR 0030).
- Sada nástrojů a prompt jsou jedna verze (`agent_version`), kterou nese i uložený návrh.
