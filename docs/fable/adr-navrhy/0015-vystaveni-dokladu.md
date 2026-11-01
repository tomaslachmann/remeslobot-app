---
status: superseded by ADR 0039
---

# Vystavení dokladu: snapshot, číslo pod zámkem, artefakty vzniknou jednou

Realizace ADR 0003. Akce `IssueDocument` v jedné transakci:
1. zamkne řádek číselné řady (`SELECT … FOR UPDATE` na `number_series` pro firmu, typ a rok) a přidělí další číslo,
2. zkopíruje údaje dodavatele (`SupplierSnapshot`) a odběratele (`BuyerSnapshot`) do dokladu a zafixuje položky a rekapitulaci DPH,
3. nastaví `issued_at`, stabilní `uuid` dokladu (ISDOC ho vyžaduje stejný při každém exportu) a stav `issued`,
4. zapíše událost zakázky a naplánuje job, který vyrenderuje **PDF/A-3 s vloženým ISDOC** a uloží ho do úložiště s kontrolním součtem.

Neměnnost hlídá i databáze: trigger `BEFORE UPDATE OR DELETE` na `documents` a `document_lines` odmítne změnu obsahových sloupců, jakmile je `issued_at` vyplněné. Měnit jde jen `job_id` (ADR 0003: přiřazení není obsah) a odvozené sloupce úhrady. Unikát `(company_id, series_id, number)`; chybu starého systému s unikátem přes uživatele tím odstraníme.

PDF a ISDOC se generují **na serveru** z uloženého snapshotu, ne v prohlížeči jako dnes. Šablona dokladu je v Typstu (malá binárka, deterministický výstup; ve verzi 0.15.1 ověřeno, že CLI umí `--pdf-standard a-3b` a knihovna má modul `pdf.attach` pro přílohy), takže ISDOC jde vložit přímo do PDF.

## Considered Options

- Generovat PDF v prohlížeči (dnešní `invoicePdf.ts`, pdf-lib): zamítnuto, doklad musí existovat nezávisle na klientovi a být stejný při každém stažení; dnešní ISDOC navíc dostává při každém exportu nové UUID.
- HTML → PDF přes headless Chromium (Gotenberg): zamítnuto pro doklady, je to stokilový kontejner a výstup se mění s verzí prohlížeče. Typst vystačí na jednu šablonu s logem a barvou.
- Číslo přidělovat při vytvoření konceptu: zamítnuto, smazaný koncept by vytvořil díru v řadě.

## Consequences

- Smazat jde jen koncept. Oprava vystaveného dokladu = dobropis (`CreditNote` s odkazem na původní doklad).
- Formát čísla (`{YYYY}{NNNN}`) si firma nastaví, ale po prvním vystavení v roce se formát dané řady zamkne.
- Variabilní symbol se odvozuje z čísla (jen číslice, max. 10).
