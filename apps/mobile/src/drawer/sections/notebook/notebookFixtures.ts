import type { DrawerNotebook, NotebookEntry } from './NotebookContent';

export const GLUE = '0192f0c1-7a3e-7000-8000-0000000000b1';
export const SILICONE = '0192f0c1-7a3e-7000-8000-0000000000b2';
export const TILES = '0192f0c1-7a3e-7000-8000-0000000000b3';
export const LADDER = '0192f0c1-7a3e-7000-8000-0000000000b4';

const entry = (id: string, text: string, rest: Partial<NotebookEntry> = {}): NotebookEntry => ({
  entry: `notebook/${id}`,
  text,
  amount: null,
  state: 'open',
  origin: 'conversation',
  job: null,
  job_title: null,
  version: 1,
  ...rest,
});

export const glue = entry(GLUE, 'Lepidlo na obklady', { amount: '2 ks' });
export const silicone = entry(SILICONE, 'Silikon bílý', { origin: 'quote', job: 'jobs/3', job_title: 'Koupelna Novák' });
export const tiles = entry(TILES, 'Obklady 30×60', { state: 'done', amount: '12 m²' });
export const ladder = entry(LADDER, 'Zavolat do půjčovny kvůli štafli');

/** Dva seznamy: Nákup s otevřenými věcmi a jednou hotovou (z deseti hotových, ukázaná je jen nejnovější), Půjčovna jen s otevřenou. */
export const notebook: DrawerNotebook = {
  lists: [
    { name: 'Nákup', open_count: 2, done_count: 10, entries: [glue, silicone, tiles] },
    { name: 'Půjčovna', open_count: 1, done_count: 0, entries: [ladder] },
  ],
};

/** Seznam jen s hotovými věcmi: Nákup po odškrtnutí všeho. */
export const allDone: DrawerNotebook = { lists: [{ name: 'Nákup', open_count: 0, done_count: 1, entries: [tiles] }] };

export const emptyNotebook: DrawerNotebook = { lists: [] };
