import type { Person } from './usePerson';

/** Role člověka, jak je pojmenovává kontrakt. */
export type PersonRole = Person['roles'][number];

/**
 * Texty kontaktů a fakturačních údajů v detailu člověka (#1565). „neověřený“, „nechce zprávy od Báry“ a názvy
 * údajů (název, IČO, adresa) jsou z tabulky chování ticketu, ostatní slova jsou volby agenta k #1565.
 * Slova rolí jsou z popisu filtru druhu `people` na serveru; role, kterou aplikace nezná, slovo nemá.
 */
export const personContactTexts = {
  contacts: 'Kontakty',
  billing: 'Fakturační údaje',
  /** Slovo vpravo u kontaktu, který zákazník uvedl sám a řemeslník ho nepotvrdil. */
  unverified: 'neověřený',
  /** Druhá cesta na číslo: tlačítko vedle řádku, které místo volání otevře SMS. */
  sms: 'SMS',
  billingFields: { name: 'Fakturační název', address: 'Adresa', ico: 'IČO', dic: 'DIČ' },
  roles: { customer: 'Zákazník', shop: 'Obchod', colleague: 'Kolega', accountant: 'Účetní', helper: 'Pomocník' } satisfies Record<PersonRole, string>,
} as const;
