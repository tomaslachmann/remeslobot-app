---
status: accepted, upřesněno ADR 0041
---

# Parťák smí zákazníkovi poslat zprávu sám, ale jen v rámci scénáře a samostatnosti

ADR 0007 říká, že AI nikdy nic neodesílá zákazníkovi a jen vytváří koncepty. Pro parťáka, který bere nepřijaté hovory a odpovídá ve výloze, to neplatí: zákazník čeká odpověď hned, ne až řemeslník slezí ze žebříku. Parťák proto smí zákazníkovi poslat zprávu sám, když jsou splněné obě podmínky: zpráva je **ve scénáři** (otázky ze seznámení, potvrzené položky ceníku, volné časy z kalendáře, šablony potvrzení a urgencí) a **samostatnost** pro tento druh práce a rozsah to dovoluje. Scénář je kód; model ho jen vyslovuje.

Pořád platí: AI pracuje jen přes doménové akce (ADR 0007). Bez potvrzení řemeslníka nikdy nevystaví ani neodešle doklad, nedá slevu, nestornuje, neeskaluje dluh, nepotvrdí za řemeslníka termín ani přijetí peněz. Cokoli mimo scénář („a sleva?“, reklamace) má jedinou akci: „Tohle vám řekne pan Hájek sám, napíšu mu to.“ Akce, které mění částku pro zákazníka nebo nejdou vrátit, vyžadují podpis zařízení po biometrii, ne jen ťuknutí (`docs/research/04-rn-nativni-plochy.md`, 2b).

## Consequences

- Mění ADR 0007 a navržený ADR 0013: odeslání zprávy v rámci scénáře je AI nástroj, odeslání dokladu ne.
- Každá zpráva od parťáka je krok v deníku s původem a do krátké lhůty jde vrátit, dokud nedošla.
- Pevné hranice (tiché hodiny 8–18, strop zpráv na zákazníka, vždy se představí jako AI) kontroluje kód před odesláním, ne model.
- Upřesněno ADR 0041: tiché hodiny a strop zpráv platí jen pro zprávy, které parťák zahajuje sám; vrátit jde jen zprávu mailem a SMS.
- Upřesněno ADR 0044 (#1791): „nepotvrdí za řemeslníka termín“ platí bez dohody o samostatnosti. Nová firma od prvního dne dohodu „ve věcech o termínech jednej sama a dej vědět“ má, takže každé podržení, které parťák udělá v rozhovoru se zákazníkem (čas vybraný zákazníkem z volných časů i čas zvolený parťákem k neurčitému přání, práce i vícedenní termín), je rovnou domluvené a řemeslník dostane oznámení; řemeslník dohodu může změnit nebo zrušit, u zákazníka „mluvím jen já“ neplatí.
- Upřesněno ADR 0041 (#1197, část 3): otázky ze seznámení už ve scénáři nejsou. Doptat se parťák smí na cokoli, otázka není tvrzení; co firma u poptávky potřebuje vědět, přinese seznámení jako rozhovor s výsledkem do paměti (#307).
- Upřesněno v ADR 0038 (#36, rozhodnutí zakladatele 3. 11. 2026): tiché hodiny nejsou konstanta 8–18, ale nastavení firmy s výchozí hodnotou Po–Pá 8–18 bez svátků, které mění jen řemeslník; nad ním platí pevná zeď 22:00–06:00. Strop jsou 3 zahajované zprávy témuž zákazníkovi za kalendářní den firmy.
- Upřesněno 5. 12. 2026 (#276, PR #1786): „podpis zařízení po biometrii“ znamená ověření přítomnosti uživatele, ne jen biometrii. Zakladatel na otázku „Podpis peněžních karet (vystavení faktury, bankovní účet): má stačit Face ID NEBO kód telefonu, nebo jen Face ID?“ zvolil doslova „Face ID nebo kód (Doporučeno)“. Vědomá změna: klíč v Secure Enclave chce `.userPresence`, takže podpis jde i kódem telefonu (v rukavicích, s rouškou, když Face ID selže) a kdo zná kód telefonu, může podepsat; klíč přežije změnu obličeje, takže zařízení nedostane nový klíč (`signing_key_exists`).
