import { assistantSays, type Assistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Texty oddílu Nastavení v Účtu (#1062, story #75). Tykání. Oddíl je jen ke čtení; změna jde větou Báře
 * (zakladatel 25. 11. 2026: „Přes Báru (Doporučeno)“). Umístění oddílu a „Změnit“ jsou z ticketu, ostatní
 * znění jsou volby agenta, ke kontrole zakladatelem. Kód texty neskládá z přirozeného jazyka, jen dosadí hodnoty.
 */
export const settingsTexts = {
  title: 'Nastavení',
  loading: 'Načítám nastavení',
  /** Jedno tlačítko pro celý oddíl: otevře rozhovor s Bárou, kde se nastavení mění větou. */
  change: 'Změnit',
  changeSpoken: ({ forms }: Assistant) => `Změnit nastavení přes ${forms.accusative}`,

  /** Hlas dvojice jméno a hlas (#1649) podle rodu z API: ženská dvojice má ženský hlas, mužská mužský. */
  voice: assistantSays('ženský hlas', 'mužský hlas'),

  fields: {
    assistant: 'Jméno a hlas',
    address: 'Oslovení',
    salutation: 'Oslovení v rozhovoru',
    nameForms: 'Tvary jména (2., 3., 4. a 7. pád)',
    workingHours: 'Pracovní doba',
    trade: 'Obor',
    region: 'Region',
    homeBase: 'Výchozí místo',
  },
  /** Jak si s člověkem říkáme, podle jména z API; neznámé jméno (novější server) se nevypíše. */
  addresses: { informal: 'Tykání', formal: 'Vykání' } as Readonly<Record<string, string>>,
  /** Údaj, který člověk zatím neřekl. */
  unset: 'Zatím neřečeno',
  /** Úseky téhož dne jsou oddělené „a“ („8:00–12:00 a 13:00–17:00“). */
  rangesJoin: ' a ',
} as const;
