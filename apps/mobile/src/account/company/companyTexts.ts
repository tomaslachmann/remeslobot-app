import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Texty oddílu Firma v Účtu (#1560, story #1556). Tykání. Oddíl je jen ke čtení; změna jde větou Báře.
 * Zdroje údajů „z registru“ a „řekl jsi“ a umístění oddílu jsou z ticketu a z rozhodnutí zakladatele
 * (25. 11. 2026: „Oddíl Firma v Účtu“, jen ke čtení, „Změnit“ přes Báru, žádný formulář). Ostatní znění
 * jsou volby agenta, ke kontrole zakladatelem. Kód texty neskládá z přirozeného jazyka, jen dosadí hodnoty.
 */
export const companyTexts = {
  title: 'Firma',
  loading: 'Načítám údaje firmy',
  /** Jedno tlačítko pro celý oddíl: otevře rozhovor s Bárou, kde se údaje a účty mění větou. */
  change: 'Změnit',
  changeSpoken: ({ forms }: Assistant) => `Změnit údaje firmy a účty přes ${forms.accusative}`,

  fields: { name: 'Jméno', ico: 'IČO', dic: 'DIČ', vat: 'DPH', address: 'Sídlo', registryEntry: 'Zápis' },
  vatPayer: 'Plátce DPH',
  vatNonPayer: 'Neplátce DPH',
  /** Odkud údaj je, podle jména z API; neznámý zdroj (novější server) se nevypíše. */
  sources: { register: 'z registru', manual: 'řekl jsi' } as Readonly<Record<string, string>>,

  accountsTitle: 'Bankovní účty',
  defaultAccount: 'výchozí',
  ibanOf: (iban: string) => `IBAN ${iban}`,
  noAccounts: { title: 'Zatím nemáš žádný účet', message: ({ forms }: Assistant) => `Řekni ${forms.dative} číslo účtu, na který ti mají zákazníci platit. Přidá ho, až to potvrdíš.` },
} as const;
