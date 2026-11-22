---
status: accepted
---

# Číslo dokladu je rok a pořadí na 10 číslic, stejné jako VS

Rozhodl zakladatel 22. 11. 2026 v #48, doslova: „Faktura = VS, dobropis s D“. Vzniklo při ISDOC (#270), který potřebuje číslo dokladu (`ID`), a týká se i PDF (#272) a QR platby (#271).

## Rozhodnutí

- **Tvar.** Číslo faktury je rok číselné řady a pořadí v ní doplněné nulami na 6 míst: `2026000015`, 10 číslic. Variabilní symbol je totéž číslo.
- **Dobropis.** Má číslo ve tvaru faktury s předponou D: `D2026000015`. Pořadí je z vlastní řady dobropisů.
- **Mez.** Pořadí v roce je nejvýš 999 999 (`NumberSeries::MAX_NUMBER`). Řada za mezí vystavení odmítne (`number_series_exhausted`) dřív, než se cokoli zapečetí. Výjimka v `documentNumber()` je jen pojistka.
- **Jedna funkce.** Číslo skládá typ dokladu v registru (`DocumentType::documentNumber()`). Faktura ho tvoří, dobropis znovu použije fakturu a přidá jen předponu. PDF, VS i ISDOC berou číslo odtud a jinde se neskládá.

## Proč se mění dřívější definice

`CONTEXT.md` dřív říkal, že číselná řada má „formát, který si firma nastaví“. Nastavitelný formát by:

- potřeboval nastavení a jeho kontrolu,
- rozbil shodu čísla s VS: VS smí mít jen číslice a nejvýš 10 znaků,
- nechal by vydaná čísla záviset na nastavení, které se mezi doklady může změnit.

Pevný tvar dá VS bez převodu a stejné číslo v PDF, ISDOC i platbě. Vydaná čísla jsou neměnná (ADR 0003), proto se tvar po pilotu měnit nemá.

## Zvažované možnosti

- Formát nastavitelný firmou: zamítnuto z důvodů výše.
