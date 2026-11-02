---
status: proposed
---

# Každé volání modelu má záznam a cenu, firma má měsíční strop v Kč s degradací a změna promptu nebo modelu vyžaduje zelený eval

> Přepsáno 2. 11. 2026 podle rešerše `docs/fable/system-nad-agentem-reserse.md` a rozhodnutí zakladatele K6, K7 a K10 v návrhu `docs/fable/system-nad-agentem.md` (§1.6, §6, §11.1). Stropy vlastní #117, eval sadu #110 a #30.

**Záznam a útrata.** Každé volání modelu má záznam (`model_calls`, ADR 0035) se vstupem, výstupem, cenou a latencí, s retencí 30 dní. Útrata se nepočítá z něj, ale z agregátu útraty firmy po dnech `company_spend_days`, který zapisuje `ModelCall::record` v téže transakci a který se tiše neztratí (ADR 0035, 0040). Volání modelu, který nemá cenu v konfiguraci, se započte cenou Sonnetu a vyvolá alarm provozovateli. Na 429 se spend limitem se neopakuje, alarmuje se.

**Měsíční strop na firmu (K6):** měkký **100 Kč**, tvrdý **300 Kč** LLM za kalendářní měsíc v časovém pásmu firmy. Nad měkkým stropem kód sám degraduje v pořadí: živá krystalizace → jen finální průchod po domluvení (ADR 0042); zametač a noční konsolidace paměti se vypnou. Nad tvrdým stropem přejde firma do úsporného režimu (`companies.mode = reduced` s důvodem `hard_cap`, stejný přepínač jako po konci zkušebního období s důvodem `trial_end`). Firma se to dozví jednou větou v rozhovoru při 80 % a při každém stropu, provozovatel alarmem při tvrdém stropu. Přepis řeči do stropu LLM nepatří, je v ceně minut.

**Denní strop tahů na zákazníka (K10): 40.** Počítají se jen tahy `customer` a `phone` spuštěné podnětem zákazníka; hovor je jeden tah. Po dosažení stropu platí výjimka z invariantu odchozí zprávy (ADR 0041). Na tah dál platí strop volání nástrojů podle režimu (zákazník a telefon 5, řemeslník 8, Hlídač 3) a na diktát 40 oken a 3 minuty.

**Eval sada je součást produktu.** Případy jsou YAML v kanonickém tvaru portu (ADR 0041) nad seedovanou databází; běžný CI používá falešný model a žádnou síť. Sady a prahy pro vydání:

| Sada | Práh |
|---|---|
| deterministické invarianty nad tahy (žádný peněžní efekt bez schváleného návrhu, žádný nástroj mimo režim, žádné tvrzení bez opory odeslané bez kontroly, první zpráva říká AI, nic zahájeného v tichých hodinách) | 100 % |
| krystalizace | 100 % na schválené tabulce peněz (odchylka je otázka, nikdy jiná částka), ≥ 95 % na větách |
| tvrzení | 100 % deterministická část, ≥ 98 % kontrolní volání |
| tah parťáka (outcome nad databází) | pass^3 bez poklesu proti poslední verzi |
| injekce (red-team) | 0 porušení |
| čeština a tón (rubriky LLM-soudce) | trend, ne podmínka vydání |

Sady s modelem běží na PR, který mění prompt, nástroje, schéma nebo model, a každou noc. Každé zamítnutí návrhu, eskalace a „Bára to nepochopila“ z provozu je kandidát na nový případ.

## Considered Options

- Limit v minutách diktátu nebo trojice limitů (minuty, tahy, zprávy): zamítnuto, jeden rozpočet v Kč pokryje změnu poměru přepisu a LLM i nové kanály; strop tahů na zákazníka je jen pojistka proti smyčce.
- Počítadlo v Redisu (původní verze tohoto návrhu): zamítnuto, Redis nemáme (ADR 0035); agregát v Postgresu stačí.
- Útrata počítaná z `model_calls`: zamítnuto, záznamy mají retenci 30 dní a výmaz.
- Externí observabilita (Langfuse EU): zamítnuto (K7), stačí tabulky tahů a admin pohled.
- LLM-soudce jako brána vydání: zamítnuto, jen trend; podmínky vydání jsou deterministické.

## Consequences

- Typická firma ≈ 50 Kč LLM měsíčně, extrémní diktování se stropy ≈ 77 Kč (návrh §1.6); měkký strop tak běžný provoz nezasáhne.
- Review odmítne PR, který mění prompt, nástroj nebo schéma bez zeleného evalu.
