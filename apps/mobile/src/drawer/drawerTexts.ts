/**
 * Texty vstupu do šuplíku a celého šuplíku na jednom místě. Nadpisy, „Otevřít celý šuplík“,
 * „Zpět k Báře“ a věta pod nadpisem jsou z návrhu (10a, 10b). Prázdný stav bez dnů, „Zkusit
 * znovu“ a popisek načítání návrh nekreslí, jsou to volby agenta k #878. Názvy přihrádek má
 * `drawerSections`.
 *
 * TODO(#457): tvary jména parťáka („k Báře“) z API; zatím výchozí „Bára“.
 */
export const drawerTexts = {
  title: 'Šuplík',
  recentDays: 'Poslední dny',
  openWhole: 'Otevřít celý šuplík',
  back: 'Zpět k Báře',
  lead: 'Všechno, co se stalo. Mění se jen tím, co uděláš ty.',
  retry: 'Zkusit znovu',
  loading: 'Načítám šuplík',
  noDays: { title: 'Zatím tu žádný den není', message: 'Jakmile spolu něco vyřídíme, najdeš tu každý den na jednom řádku.' },
} as const;
