/**
 * Texty přiřazení místnosti bez člověka (#477). Návrh obrazovku nemá: věty a popisky jsou volby
 * agenta k #477 ze sdílených komponent, vzhled schvaluje zakladatel ve Storybooku. Věta po
 * přiřazení je Bářina (rozhodnutí zakladatele 5. 11. 2026 „Bára to řekne hned“); „Bez odpovědi
 * nezůstala žádná.“ je stejná jako ve větě souhlasu karty na serveru. Počty stojí v závorce,
 * ať se nic neskloňuje a jméno zůstane v 1. pádě, jak ho dodal server.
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
    assigned: (name: string) => `Přiřadila jsem místnost: ${name}.`,
    moved: (count: number) => (count === 0 ? 'Žádná zpráva nepřibyla.' : count === 1 ? 'Přibyla zpráva z místnosti.' : `Přibyly zprávy z místnosti (${count}).`),
    unanswered: (count: number) => (count === 0 ? 'Bez odpovědi nezůstala žádná.' : count === 1 ? 'Bez odpovědi zůstala zpráva:' : `Bez odpovědi zůstaly zprávy (${count}):`),
    /** Řádek zprávy bez odpovědi: kdy přišla a co v ní stojí. */
    message: (time: string, body: string) => `${time} · ${body}`,
    dismiss: 'Rozumím',
  },
} as const;
