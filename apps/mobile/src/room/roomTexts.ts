/**
 * Texty obrazovky místnosti na jednom místě. „Zpět k Báře“, „Všechno“ a proužek bez signálu jsou
 * z návrhu (hlavička, 17a, 27d); prázdné stavy a popisky pro čtečku návrh nekreslí, jsou to volby
 * agenta k #183 (prázdná místnost podle rozhodnutí manažera k #183).
 *
 * TODO(#457): jméno parťáka a jeho tvary („Bára“, „k Báře“, „Bářiny“) z API; zatím výchozí „Bára“.
 * TODO(#458): krátké jméno člověka („Horáková“ v 17a) a člověk bez jména jeho identifikátorem;
 * zatím celé jméno a „Bez jména“.
 */
export const roomTexts = {
  assistantName: 'Bára',
  back: 'Zpět k Báře',
  everyone: (name: string) => `Místnost · ${name} vidí tvoje i Bářiny zprávy`,
  narrowed: (job: string) => `Místnost · zúženo na ${job}`,
  unnamed: 'Bez jména',
  all: 'Všechno',
  filter: 'Zúžit historii na zakázku',
  offline: 'Nejsi online. Ukazuju poslední stav.',
  retry: 'Zkusit znovu',
  loading: 'Načítám historii místnosti',
  loadingOlder: 'Načítám starší zprávy',
  empty: { title: 'Zatím tu nic není', message: 'Jakmile si napíšete, uvidíš tu každou zprávu, kdo ji psal a kudy šla.' },
  emptyJob: { title: 'K téhle zakázce tu nic není', message: 'Zprávy k ní se tu ukážou, jakmile o ní bude řeč.' },
} as const;
