# Zakázka je centrum modelu a poptávka je její stav

Všechno, co řemeslník dělá, se váže k **zakázce**: nabídky, termíny, fotky, protokol i doklady. Poptávka není samostatná entita, ale první stav zakázky. Stav zakázky se odvozuje z událostí (odeslaná nabídka, schválení, protokol, vystavení, platba) a jde ručně přepsat. Řemeslník myslí v zakázkách, ne v typech dokladů, a jediný objekt se stavy odstraní převody „poptávka → zakázka“ i duplicitní data, které starý systém měl.

## Consequences

- Faktura může existovat i bez zakázky (rychlá faktura). Je to jediná výjimka. K zakázce se dá přiřadit i dodatečně, protože zařazení není obsahem dokladu (ADR 0003).
- Zakázka může mít víc nabídek (vícepráce). Domluveno nastane schválením první z nich.
- „Inbox poptávek“ je jen filtr zakázek ve stavu poptávka.
- Zákazník, který má jen ztracené poptávky, se v seznamu zákazníků nezobrazuje.
