/** Texty oddílu „Dokumenty“ v detailu zakázky a člověka (#2286). */
export const papersTexts = {
  title: 'Dokumenty',
  loading: 'Načítám dokumenty',
  moreFailed: 'Další dokumenty se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.',
  /** Slovo ke stavu dokumentu (`Paper::state()`). */
  states: { draft: 'Rozepsaný', partly_signed: 'Čeká na další podpis', signed: 'Podepsaný' },
} as const;
