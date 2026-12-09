/**
 * Texty přiřazení místnosti bez člověka (#477). Návrh obrazovku nemá: věty a popisky jsou volby
 * agenta k #477 ze sdílených komponent, vzhled schvaluje zakladatel ve Storybooku. Věta po
 * přiřazení (rozhodnutí zakladatele 5. 11. 2026 „Bára to řekne hned“) má znění věty souhlasu karty
 * z `apps/api/app/Domain/Proposals/Commands/AssignRoom/AssignRoomCommand.php` (`outcomeNote`,
 * konstanty MOVED, MOVED_ONE, UNANSWERED, UNANSWERED_ONE, ALL_ANSWERED); změní-li se tam, změní se i tady.
 * Jméno zůstává v 1. pádě, jak ho dodal server; nic se neskloňuje.
 */
export const assignmentTexts = {
  prompt: 'Zprávy z téhle místnosti zatím nepatří žádnému člověku.',
  open: 'Přiřadit člověka',
  title: 'Komu místnost patří',
  people: 'Vyber z lidí',
  loadingPeople: 'Načítám lidi',
  noPeople: 'Zatím tu nikoho nemáš. Založ nového níž.',
  morePeople: 'Další lidé',
  retry: 'Zkusit znovu',
  /** Hodnota vpravo u člověka, kterému se právě přiřazuje. */
  assigning: 'Přiřazuju…',
  /** Nápověda řádku člověka pro čtečku. */
  assignHint: 'Přiřadí místnost i její zprávy tomuto člověku',
  newPerson: 'Nebo založ nového',
  nameLabel: 'Jméno nového člověka',
  create: 'Založit a přiřadit',
  report: {
    /** Server větu pro 0 přesunutých zpráv nemá (`outcomeNote` vrací `null`): neutrální volba agenta k #477. */
    nothingMoved: (who: string) => `Místnost je teď u ${who}.`,
    moved: (count: number, who: string) => (count === 1 ? `Zpráva z místnosti je teď u ${who}.` : `Zprávy z místnosti (${count}) jsou teď u ${who}.`),
    /** Časy zpráv bez odpovědi od nejstarší, oddělené „; “, jako na serveru. */
    unanswered: (times: readonly string[]) =>
      times.length === 0 ? 'Bez odpovědi nezůstala žádná.' : times.length === 1 ? `Bez odpovědi zůstala zpráva (${times[0]}).` : `Bez odpovědi zůstaly zprávy (${times.join('; ')}).`,
    /** Řádek zprávy bez odpovědi: kdy přišla a co v ní stojí. */
    message: (time: string, body: string) => `${time} · ${body}`,
    dismiss: 'Rozumím',
  },
} as const;
