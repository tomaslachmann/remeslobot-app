import { contactRouteOf, type ContactRoute } from '@/links/external/contactRoutes';
import { personContactTexts } from './personContactTexts';
import type { Person } from './usePerson';

const texts = personContactTexts;

type Billing = NonNullable<Person['billing']>;

/** Jedna řádka kontaktu: co ukázat a kam vede ťuknutí (`route` chybí u druhu, který aplikace nezná). */
export type ContactRow = {
  readonly key: string;
  readonly value: string;
  /** Slovo druhu („Telefon“); druh, který aplikace nezná, ho nemá. */
  readonly kind: string | undefined;
  /** Co ťuknutí udělá („Zavolá na číslo“); u neznámého druhu nic. */
  readonly hint: string | undefined;
  readonly verified: boolean;
  readonly route: ContactRoute | undefined;
};

const wordOf = (words: Readonly<Record<string, string>>, type: string) => (Object.hasOwn(words, type) ? words[type] : undefined);

/** Ověřené kontakty člověka, pak neověřené, v pořadí od serveru; neověřený se pozná podle `verified`. */
export function contactRows({ identifiers, unverified_contacts }: Pick<Person, 'identifiers' | 'unverified_contacts'>): ContactRow[] {
  const row = (verified: boolean) => ({ type, value }: { type: string; value: string }): ContactRow => ({ key: `${verified}:${type}:${value}`, value, kind: wordOf(texts.kinds, type), hint: wordOf(texts.hint, type), verified, route: contactRouteOf(type) });

  return [...identifiers.map(row(true)), ...unverified_contacts.map(row(false))];
}

/** Slova rolí člověka; role, kterou aplikace nezná, tu není. */
export const roleWords = ({ roles }: Pick<Person, 'roles'>): string[] => roles.flatMap((role) => wordOf(texts.roles, role) ?? []);

/** Adresa na dvě řádky jako na obálce („Dlouhá 12, 110 00 Praha“); chybějící části vynechá. */
export function addressLine({ street, building_number, city, postal_code, country }: NonNullable<Billing['address']>): string {
  const streetLine = [street, building_number].filter((part) => part !== null).join(' ');
  const town = [postal_code, city].filter((part) => part !== null).join(' ');

  return [streetLine, town, country].filter((part) => part !== null && part !== '').join(', ');
}

/** Řádky fakturačních údajů: jen ty, které člověk má; popisek a hodnota. */
export function billingRows(billing: Billing): { label: string; value: string }[] {
  const fields = [
    { label: texts.billingFields.name, value: billing.name },
    { label: texts.billingFields.ico, value: billing.ico },
    { label: texts.billingFields.dic, value: billing.dic },
    { label: texts.billingFields.address, value: billing.address === null ? null : addressLine(billing.address) },
  ];

  return fields.flatMap(({ label, value }) => (value === null || value === '' ? [] : [{ label, value }]));
}
