---
status: accepted
date: 2026-10-30
---

# Stav zakázky se počítá z událostí a peníze jsou samostatná osa

Stav zakázky (`JobStatus`) je uložený sloupec, který po každé události v téže transakci přepočítá čistá funkce `JobStatusPolicy::next(current, event)`. Automatický přechod nastane jen **dopředu** (vyšší pořadí ve workflow) a nikdy z koncového stavu. Ruční změna je událost `status_overridden` a platí, dokud ji nepřebije pozdější automatický přechod dopředu. Přeskočení stavů je přirozené (schválení nabídky u zakázky ve stavu poptávka ji posune rovnou do „domluveno“).

Navrhuji ale oddělit peníze: workflow končí stavem **dokončeno** a „vyfakturováno / zaplaceno“ se odvozuje zvlášť jako **stav úhrady zakázky** (`JobBillingState`: nic / k úhradě / po splatnosti / uhrazeno) z vystavených dokladů a plateb. UI je může zobrazit jako jeden štítek („Dokončeno · zaplaceno“) i jako jeden filtr.

Důvod: zálohová faktura se vystavuje a platí **před** prací. Při lineárním stavu by zakázka se zaplacenou zálohou byla podle S3 „zaplacená“ dřív, než začne, nebo by vystavení zálohy posunulo zakázku do „vyfakturováno“ ve chvíli, kdy je teprve domluvená. Vícepráce (S2) navíc vrací zakázku z „zaplaceno“ zpět. Dvě osy tyto situace popíšou bez výjimek.

## Considered Options

- Lineární stav včetně peněz (Q13, CONTEXT.md): zamítnuto z důvodu výše; vyžaduje speciální pravidla pro zálohy a vícepráce.
- Stav jen odvozený, bez uloženého sloupce: zamítnuto, filtry a seznamy potřebují index a ruční přepis potřebuje místo, kde žije.

## Consequences

- Vyžaduje úpravu CONTEXT.md (pojmy Vyfakturováno/Zaplaceno přesunout ze Stavu zakázky do Stavu úhrady) a Q13/S3 v rozhodnutích.
- Tabulka `job_events` je append-only a slouží i jako timeline zakázky.
- `JobStatusPolicy` je čistá funkce, testuje se tabulkou případů (TDD).
