---
status: superseded by ADR 0039
---

# Částky jsou celá čísla v haléřích a DPH se počítá z rekapitulace

Všechny částky se ukládají jako `bigint` v haléřích a v PHP se s nimi pracuje přes hodnotový objekt `Money` (bez floatů). Množství je `numeric(12,3)`. Položka nese cenu za jednotku **bez DPH** u plátce (u neplátce prostě cenu), sazbu a režim (`standard`, `reverse_charge`, `exempt`). DPH se počítá jednou za doklad v rekapitulaci po sazbách (základ součtem položek, daň = základ × sazba, zaokrouhlení na haléře), ne součtem zaokrouhlených daní po řádcích. Výpočet je jedna čistá funkce `DocumentTotals::calculate()` sdílená nabídkou, fakturou, zálohou i dobropisem a stejný výsledek se zapisuje do PDF, ISDOC i QR.

Řemeslník může zadávat i ceny s DPH (přepínač v UI); převod na cenu bez DPH se zaokrouhlí na haléře hned při zadání, aby se doklad dál počítal jen zdola.

## Considered Options

- Float a výpočet z ceny s DPH po řádcích (dnešní `invoiceIsdoc.ts` a `invoicePdf.ts`): zamítnuto, dvě nezávislé kopie výpočtu a součet zaokrouhlených řádků se může lišit od rekapitulace o haléře.
- `numeric(14,2)` v Kč: možné, ale `Money` nad celými čísly je v PHP i TS jednodušší a nezaokrouhluje skrytě.

## Consequences

- Golden testy: sada dokladů (plátce, neplátce, § 92e, záloha a vyúčtování, dobropis) s očekávanými částkami, které ověří účetní. Stejná sada ověřuje PDF, ISDOC i SPD.
- Otevřené pro účetní: zaokrouhlení celkové částky na koruny při platbě v hotovosti a výpočet DPH u daňového dokladu k přijaté platbě (metoda shora).
