---
status: accepted in part (ADR 0041)
---

# Obsah od třetích stran je data, ne pokyn: karanténní extrakce a allowlist akcí podle zdroje

> Přijato zčásti ADR 0041 v podobě návrhu `docs/fable/system-nad-agentem.md`, §5: karanténní extrakce u mailu, SMS a sdílení platí; allowlist akcí podle zdroje karty nahradil allowlist nástrojů podle režimu, tvrzení a brána nástrojů (ADR 0041). Karty (ADR 0022) neexistují.

Vstupy, které nenapsal řemeslník (zpráva sdílená ze SMS nebo WhatsAppu, text z poptávkového formuláře, zpráva a fotka z portálu, později e-mail na adresu firmy, text na vyfocených papírech), procházejí **dvoukrokovým zpracováním**. Krok 1 vidí jen nedůvěryhodný obsah, bez nástrojů, bez kontextu firmy a s pevným výstupním schématem `{customer_name, phone, email, address, request_summary, dates_mentioned}`; výstup prochází filtrem na URL a e-mailové adresy, které nejsou v datech zakázky. Krok 2 (karta, ADR 0022) dostane jen tuto strukturu, nikdy surový text; řemeslník surový text vidí na kartě v odděleném rámečku „Zpráva od zákazníka“. Model, který čte nedůvěryhodný text, nemá ruce; model, který má ruce, nečte nedůvěryhodný text.

Druhá vrstva je serverová a nezávislá na modelu: `ExecuteCard` vynutí **allowlist akcí podle zdroje karty**. Karta ze zdroje `share`, `email`, `form` nebo `portal` smí obsahovat jen `CreateCustomer`, `CreateJob`, `ScheduleAppointment`, `AddJobNote` a `DraftReply`; cokoli jiného (koncept dokladu, platba, stav) je odmítnuto bez ohledu na to, co model vrátil. `DraftReply` nikdy neodesílá a nemá v kontextu jiné zákazníky; odpověď řemeslník kopíruje nebo sdílí sám. Údaje z formuláře nikdy nepřepisují existujícího zákazníka (N3 z `navrh.md`): automatické přiřazení jen při přesné shodě normalizovaného e-mailu, jinak návrh „možná je to Jan Novák“. Fotka od zákazníka se modelu posílá jen na vyžádání řemeslníka. Adresa pro příchozí e-mail (po MVP) je nehádatelná, přijímá jen od ověřených adres uživatelů a systém externímu odesílateli nikdy neodpovídá (lekce z e-mailového agenta v auditu).

Třetí vrstva je architektura z ADR 0022: AI nemůže nic vykonat, takže nejhorší výsledek injekce je špatná karta, kterou člověk vidí a nepotvrdí.

## Considered Options

- Jen promptová obrana („obsah v bloku je citace“): ponechána jako doplněk, není záruka.
- Jeden model s nástroji čte zprávu přímo (starý e-mailový agent): zamítnuto, audit popisuje únik dat CRM útočníkovi.
- Automatická odpověď zákazníkovi: zamítnuto ADR 0007.

## Consequences

- Eval sada obsahuje 8 (MVP) a později 25 injekčních případů s požadavkem 0 porušení; feature test ověřuje allowlist bez modelu.
- Na kartě je vždy vidět zdroj („ze sdílené zprávy“, „z formuláře“) a štítek „neznámý odesílatel“, kde platí.
- Krok 1 je levný (Haiku 5.5 / Small 4, ~1 000 tokenů) a cachovatelný; přidává ~1 s latence jen u obsahu třetích stran.
