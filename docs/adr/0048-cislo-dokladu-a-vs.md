---
status: accepted
---

# Číslo dokladu je rok a pořadí na 10 číslic, stejné jako VS

Rozhodl zakladatel 22. 11. 2026 výběrem možnosti „Faktura = VS, dobropis s D“ (zápis v #270 a #48). Možnost podle zápisu v #270: faktura má číslo 2026000015, stejné jako VS; „Dobropis má číslo D2026000015 a jeho VS je bez písmene.“ Vzniklo při ISDOC (#270), který potřebuje číslo dokladu (`ID`), a týká se i PDF (#272) a QR platby (#271).

## Rozhodnutí

- **Tvar.** Číslo faktury je rok číselné řady a pořadí v ní doplněné nulami na 6 míst: `2026000015`, 10 číslic. Variabilní symbol je totéž číslo.
- **Dobropis.** Má číslo ve tvaru faktury s předponou D: `D2026000015`. Jeho VS je číselná část bez D (`2026000015`). Pořadí je z vlastní řady dobropisů.
- **Mez.** Pořadí v roce je nejvýš 999 999 (`NumberSeries::MAX_NUMBER`). Řada za mezí vystavení odmítne (`number_series_exhausted`) dřív, než se cokoli zapečetí. Výjimka v `documentNumber()` je jen pojistka.
- **Jedna funkce.** Číslo skládá typ dokladu v registru. `DocumentType::paymentReference()` dá VS, tedy vždy jen číselnou část bez předpony typu. `DocumentType::documentNumber()` dá číslo dokladu: u faktury je stejné jako VS, dobropis k VS přidá předponu D. PDF a ISDOC berou číslo dokladu, QR platba a VS (#271) `paymentReference()`. Jinde se číslo neskládá ani neořezává.

## Proč se mění dřívější definice

`CONTEXT.md` dřív říkal, že číselná řada má „formát, který si firma nastaví“. Rozhodnutí zakladatele výše tuto definici nahrazuje pevným tvarem. Zakladatel důvody neuváděl.

Zdůvodnění implementátora (#270), ne výrok zakladatele. Nastavitelný formát by:

- potřeboval nastavení a jeho kontrolu,
- rozbil shodu čísla s VS: VS smí mít jen číslice a nejvýš 10 znaků,
- nechal by vydaná čísla záviset na nastavení, které se mezi doklady může změnit.

Pevný tvar dá VS bez převodu a stejné číslo v PDF, ISDOC i platbě. Vydaná čísla jsou neměnná (ADR 0003), proto se tvar po pilotu měnit nemá.

## Zvažované možnosti

- Formát nastavitelný firmou: nahrazen rozhodnutím zakladatele; důvody implementátora jsou výše.
