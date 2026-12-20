import type { AccountSettings, NameForms } from './useAccountSettings';

/** Řemeslník, který o sobě řekl všechno: ukázka pro Storybook a testy. */
export const told: AccountSettings = {
  trade: 'podlahář',
  region: 'Brno a okolí',
  timezone: 'Europe/Prague',
  working_hours: {
    company: [],
    member: null,
    effective: [1, 2, 3, 4].map((day) => ({ day, ranges: [{ from: '08:00', to: '16:00' }] })).concat([{ day: 5, ranges: [{ from: '08:00', to: '12:00' }] }]),
  },
  home_base: { address: 'Krátká 3, 602 00 Brno' },
  address: 'informal',
  salutation: 'pane Hájku',
};

/** Tvary jména, jak je navrhl model. */
export const hajek: NameForms = {
  name: 'František Hájek',
  short_name: 'Hájek',
  initial: 'H',
  name_forms: { genitive: 'Hájka', dative: 'Hájkovi', accusative: 'Hájka', instrumental: 'Hájkem' },
};

/** Nový člověk: nic neřekl a model tvary ještě nenavrhl. */
export const nothingYet: AccountSettings = {
  ...told,
  trade: null,
  region: null,
  working_hours: { company: [], member: null, effective: [] },
  home_base: null,
  address: 'formal',
  salutation: null,
};
