import { countForm } from '@/text/countForm';

/**
 * Texty přihrádky Zápisník (#1585). Seznamy pojmenovává řemeslník nebo Bára (rozhodnutí zakladatele 18. 12. 2026,
 * „volné seznamy“), proto tu žádný název seznamu není: nadpis nese jméno z dat. Všechny věty jsou volby agenta
 * k #1585; prázdný stav je v `drawerTexts.sections.notebook.empty`.
 */
export const notebookTexts = {
  loading: 'Načítám zápisník',
  /** Dlaždice: počet otevřených věcí ve všech seznamech. */
  tile: (count: number) => countForm(count, { zero: 'nic otevřeného', one: 'otevřená věc', few: 'otevřené věci', many: 'otevřených věcí' }),
  /** Nadpis odškrtnutých věcí seznamu; číslo je jejich počet v seznamu celkem, i když přihrádka jich ukáže nejvýš sto. */
  done: 'Hotovo',
  /** Co ťuknutí na řádek udělá, čtečka to řekne po popisku. */
  hint: { markDone: 'Odškrtne věc', reopen: 'Vrátí věc mezi otevřené' },
};
