import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { PersonBilling, PersonContacts } from './PersonContacts';
import type { Person } from './usePerson';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const person: Person = {
  address: 'people/p-1',
  name: 'Jana Horáková',
  short_name: 'Horáková',
  initial: 'H',
  name_forms: null,
  identifier: '+420 777 123 456',
  kind: 'individual',
  roles: ['customer'],
  identifiers: [
    { type: 'phone', value: '+420 777 123 456' },
    { type: 'phone', value: '+420 602 000 111' },
    { type: 'email', value: 'jana@example.cz' },
  ],
  unverified_contacts: [],
  contact_refused: false,
  billing: null,
  created_at: null,
  jobs_count: 0,
  jobs: [],
  room_id: null,
};

const show = (who: Person) => renderNative(<PersonContacts person={who} />);

it('člověk se dvěma čísly a e-mailem má tři řádky, ťuknutí zavolá nebo otevře poštu', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const screen = await show(person);

  expect(textsOf(screen)).toEqual(['Kontakty', '+420 777 123 456', 'Telefon', 'SMS', '+420 602 000 111', 'Telefon', 'SMS', 'jana@example.cz', 'E-mail']);

  await tap(byLabel(screen, '+420 602 000 111, Telefon'));
  await tap(byLabel(screen, 'jana@example.cz, E-mail'));

  expect(openURL.mock.calls).toEqual([['tel:+420602000111'], ['mailto:jana@example.cz']]);
});

it('tlačítko SMS otevře SMS na to číslo, pošta ho nemá', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const screen = await show({ ...person, identifiers: [{ type: 'email', value: 'jana@example.cz' }, { type: 'phone', value: '+420 777 123 456' }] });

  await tap(buttonNamed(screen, 'SMS'));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('sms:+420777123456');
  expect(visibleToReaderOf(screen).filter((node) => node.props.accessibilityLabel === 'SMS')).toHaveLength(1);
});

it('neověřený kontakt je označený, ťuknutí na něj ale funguje stejně', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const screen = await show({ ...person, identifiers: [], unverified_contacts: [{ type: 'phone', value: '+420 777 123 456' }] });

  expect(byLabel(screen, '+420 777 123 456, Telefon, neověřený')).toBeDefined();
  await tap(byLabel(screen, '+420 777 123 456, Telefon, neověřený'));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('tel:+420777123456');
});

it('druh kontaktu, který aplikace nezná, se ukáže bez ťuknutí', async () => {
  const screen = await show({ ...person, identifiers: [{ type: 'fax', value: '123' }] });

  expect(textsOf(screen)).toEqual(['Kontakty', '123']);
  expect(byLabel(screen, '123')?.props.accessibilityRole).toBeUndefined();
});

it('se zákazem je pod kontakty řádek „nechce zprávy od Báry“, i když kontakt není', async () => {
  const screen = await show({ ...person, identifiers: [], contact_refused: true });

  expect(textsOf(screen)).toEqual(['Kontakty', 'Horáková nechce zprávy od Báry. Od tebe zpráva odejde.']);
});

it('řádek zákazu čtečka přečte jako větu za kontakty, není skrytý', async () => {
  const screen = await show({ ...person, contact_refused: true });
  const read = visibleToReaderOf(screen).flatMap((node) => (node.type === 'Text' ? node.children.filter((child) => typeof child === 'string') : []));

  expect(read.at(-1)).toBe('Horáková nechce zprávy od Báry. Od tebe zpráva odejde.');
  expect(byLabel(screen, '+420 777 123 456, Telefon')).toBeDefined();
});

it('bez kontaktu a bez zákazu oddíl chybí', async () => {
  const screen = await show({ ...person, identifiers: [] });

  expect(textsOf(screen)).toEqual([]);
});

it('fakturační údaje: název, IČO, DIČ a adresa, jen co člověk má; bez nich oddíl chybí', async () => {
  const full = await renderNative(
    <PersonBilling billing={{ name: 'Nováková Interiéry', ico: '27074358', dic: 'CZ27074358', address: { street: 'Dlouhá', building_number: '12', city: 'Praha', postal_code: '110 00', country: null } }} />,
  );
  const partial = await renderNative(<PersonBilling billing={{ name: null, ico: '27074358', dic: null, address: { street: null, building_number: null, city: 'Praha', postal_code: null, country: null } }} />);
  const none = await renderNative(<PersonBilling billing={null} />);

  expect(textsOf(full)).toEqual(['Fakturační údaje', 'Nováková Interiéry', 'Fakturační název', '27074358', 'IČO', 'CZ27074358', 'DIČ', 'Dlouhá 12, 110 00 Praha', 'Adresa']);
  expect(textsOf(partial)).toEqual(['Fakturační údaje', '27074358', 'IČO', 'Praha', 'Adresa']);
  expect(textsOf(none)).toEqual([]);
});
