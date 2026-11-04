/**
 * Texty obrazovky místnosti. „Zpět k Báře“ a proužek bez signálu jsou z návrhu (hlavička,
 * 27d); prázdné stavy a popisky pro čtečku návrh nekreslí, jsou to volby agenta k #183.
 */
export const roomTexts = {
  back: 'Zpět k Báře',
  filter: 'Zúžit historii na zakázku',
  offline: 'Nejsi online. Ukazuju poslední stav.',
  retry: 'Zkusit znovu',
  loading: 'Načítám historii místnosti',
  empty: { title: 'Zatím tu nic není', message: 'Jakmile si se zákazníkem napíšete, uvidíš tu každou zprávu i kudy přišla.' },
  emptyJob: { title: 'K téhle zakázce tu nic není', message: 'Zprávy k ní se tu ukážou, jakmile o ní bude řeč.' },
} as const;
