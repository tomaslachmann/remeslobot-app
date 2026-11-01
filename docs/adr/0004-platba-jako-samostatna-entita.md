# Platba je samostatná entita, ne příznak na dokladu

V MVP řemeslník platby označuje ručně, přesto je **platba** samostatný záznam se zdrojem (ručně / banka), částkou a datem, který se páruje s dokladem. Doklad pak může být uhrazen částečně, víc platbami a později i automaticky z banky (Fio API, import výpisů), aniž by se měnil model. Příznak `paid` by byl jednodušší, ale integrace s bankou je plánovaná a předělávka by se dotkla všech dokladů.
