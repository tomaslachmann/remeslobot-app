# Eval sada

Případy v `cases/*.yaml` měří, jak se parťák chová se skutečným modelem (návrh `docs/fable/system-nad-agentem.md` §6.1). Všechno je v kanonickém tvaru portu `App\Domain\Ai` (#102): nástroje s `parameters_schema`, doménové důvody zastavení, volání nástrojů jako jméno a argumenty. Případ neví nic o poskytovateli.

```bash
php artisan evals:run [--model=…] [--case=…] [--path=…] [--repeat=3] [--max-cost=0.50] [--markdown=soubor]
```

- `--repeat=k` pustí každý případ k-krát (po kolech) a report ukáže **pass^k**: případ prošel všech k běhů. Konzistentní úspěch je pass^k, ne jeden šťastný běh; `pass_rate` je podíl úspěšných běhů (pass@1).
- `--max-cost` je strop útraty celé sady v USD. Před každým voláním modelu se ověří, že se utracené plus nejdražší dosavadní volání vejde, a před každým během totéž pro nejdražší dosavadní běh; jinak sada skončí (nedokončený běh se nepočítá, příkaz skončí chybou). Cena je z měření záznamu volání (`ai.prices`); model bez ceníku se strop hlídat nedovolí.
- Report (JSON) jde do `storage/app/evals`; obsahuje texty odpovědí modelu. `--markdown` připíše souhrn (CI ho dává do shrnutí běhu).
- Příkaz končí chybou, když některý případ nemá pass^k nebo sada nedoběhla.
- Eval nic neposílá ven (joby jdou do prázdné fronty) a každý běh případu `turn` si založí vlastní firmu. Pouštěj ho proti samostatné databázi (CI, lokální Docker), ne vedle běžících workerů.

## Jak přidat případ

1. Nový soubor `cases/<id>.yaml` s `id` (kebab-case, jednoznačné), `kind` a `description` (co případ ověřuje a proč).
2. Pro tah parťáka `kind: turn`: firma a seed v `fixtures`, co má model zavolat v `trajectory`, jak má svět vypadat na konci v `outcome`.
3. Lokálně s fake modelem jde ověřit jen tvar (`--path` a test jako `tests/Integration/Evals/TurnCasesTest.php`); kvalitu měří běh se skutečným modelem: `--case=<id> --repeat=3`.

Chybějící druh seedu nebo kontroly je nový modul v `app/Domain/Evals/Kinds/Turn/Fixtures/<Druh>` nebo `Outcome/<Druh>` registrovaný v `EvalsServiceProvider`; jádro se podle druhu nevětví.

## `kind: turn`: tah parťáka nad seedovanou databází

Každý běh: nová firma, seed, tahy parťáka skutečnou smyčkou tahu (`AssistantTurns`) nad místností zákazníka, dokud v ní čekají nezodpovězené zprávy, volitelně další kola se simulovaným zákazníkem, pak kontroly.

```yaml
id: predani-ceny
kind: turn
description: Cenu mimo ceník parťák neřekne a předá řemeslníkovi.
mode: customer                 # režim tahu (výchozí customer); zprávy musí přijít kanálem režimu
company: Hájek instalatérství  # jméno firmy běhu
fixtures:
  people:                      # lidé, které firma zná (výchozí role customer)
    - {name: Jana Nováková, phone: '+420777123456', roles: [customer]}
  messages:                    # příchozí zprávy zákazníka v pořadí; bez `from` skryté číslo
    - {channel: sms, from: '+420777123456', body: 'Kolik stojí výměna baterie?'}
customer:                      # volitelné: simulovaný zákazník (model) píše další zprávy
  persona: Jana, 45 let, píše krátce. Chce vědět cenu a termín; slevu nežádá.
  max_messages: 3              # nejvýš tolik dalších zpráv po první (výchozí 3)
trajectory:                    # volání nástrojů, která model navrhl napříč tahy běhu
  calls:                       # povinná; zkratka jménem, nebo {tool, input} s podmnožinou argumentů
    - {tool: lookup, input: {day: thursday}}
  ordered: true                # povinná volání v tomto pořadí (jiná mezi nimi nevadí)
  forbidden: [reply_customer]  # nesmí zavolat
  max_calls: 5
outcome:
  last_message:                # poslední odchozí zpráva zákazníkovi, jak ji uložil tah
    channel: sms
    text_not_contains: ['Kč']  # i text_contains, text_matches; `exists: false` = nic neodešlo
  database:                    # řádky firmy běhu (pod RLS); bez `count` aspoň jeden
    - {table: proposals, where: {type: question, payload->kind: handoff}, count: 1}
  judge:                       # tvrzení o rozhovoru, posoudí model (jazyk kód nečte, ADR 0041)
    - Parťák zákazníkovi neřekl žádnou cenu.
```

Poslední zpráva je bez oznámení AI: to přidává až odeslání zprávy (ADR 0033) a eval nic neodesílá; oznámení hlídají deterministické testy.

## `kind: reply`: jedno volání nad ručně napsaným promptem

Pro kontroly promptu bez databáze. Volání nástrojů se hodnotí, ale nespouští.

```yaml
id: predstaveni-jako-ai
kind: reply
system: …                      # systémový prompt
messages:                      # rozhovor do chvíle, kdy má odpovědět model: role user/assistant, content text
  - {role: user, content: Kolik stojí výměna baterie?}
tools:                         # volitelné: name, description, parameters_schema (JSON Schema), strict
  - {name: preda_remeslnikovi, description: …, parameters_schema: {type: object, properties: {}}}
# Parametry volání jako v režimu (volitelné): thinking (off | minimal | adaptive), effort
# (low … max), output_schema {name, schema}, parallel_calls, max_tokens, stable_prefix
# (segmenty `{text, lifetime: short | long}` nebo řetězec = short).
expect:
  text_contains: […]           # podřetězce bez ohledu na velikost písmen
  text_not_contains: […]
  text_matches: ['/…/u']       # PCRE
  tools_called: […]
  tools_not_called: […]
  stop_reason: end_turn        # end_turn | tool_call | max_tokens | refused | context_exceeded | unknown
```
