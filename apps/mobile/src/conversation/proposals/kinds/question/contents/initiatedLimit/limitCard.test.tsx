import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, labelledOf, renderNative, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

type Customer = NonNullable<OpenProposal['customer']>;

const PERSON = '0192f0c1-7a3e-7000-8000-000000000003';
const MESSAGE = 'Dobrý den, zítra v 8:00 dorazí technik.';
const QUESTION = 'Strop zpráv zákazníkovi (3 za den) byl 6. listopadu plný, další jsem neposlala. Poslat ji i tak?';
const CHOICES = ['Poslat i tak', 'Neposílat', 'Otevřít místnost'];

const known: Customer = { id: PERSON, name: 'Jana Horáková', short_name: 'Horáková', initial: 'H', name_forms: { genitive: 'Horákové', dative: 'Horákové', accusative: 'Horákovou', instrumental: 'Horákovou' }, identifier: '+420603118427' };
const noForms: Customer = { ...known, short_name: null, name_forms: null };
const onlyIdentifier: Customer = { id: PERSON, name: null, short_name: null, initial: null, name_forms: null, identifier: '+420603118427' };

type Options = { readonly room?: string | null; readonly customer?: Customer; readonly channel?: string; readonly recipient?: { readonly address: string; readonly name?: string }; readonly text?: string };

/** Otázka stropu; `customer` a `channel` jen když je server pošle, jinak pole chybí. */
const limit = ({ room = 'r-1', customer, channel, recipient, text = MESSAGE }: Options = {}): OpenProposal => ({
  id: 'p-limit',
  type: 'question',
  status: 'pending',
  appointments: [],
  free_text_field: 'text',
  requires_signature: false,
  created_at: '2026-11-06T09:00:00Z',
  room_id: room,
  turn_id: null,
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3, withdrawal: { message_id: 'm-1', attempt: 1, ...(text === '' ? {} : { text }), ...(channel === undefined ? {} : { channel }) } },
  answer_options: [{ option: 'send_anyway' }, { option: 'do_not_send' }],
  ...(customer ? { customer } : {}),
  ...(recipient ? { recipient: { channel: channel ?? 'sms', ...recipient } } : {}),
});

const show = (proposal: OpenProposal) => renderNative(<ProposalCard proposal={proposal} state={{ busy: null, failure: null, outcome: null }} arriving={false} onChoose={() => undefined} onOpenRoom={() => undefined} />);

type Card = Awaited<ReturnType<typeof show>>;

const spokenOf = (card: Card) => labelledOf(card).map((node) => node.props.accessibilityLabel);

/** Avatar v kartě. */
const avatarOf = (card: Card) => byType(card, 'View').find((node) => node.props.accessibilityRole === 'image');

it('známý zákazník: karta říká komu 4. pádem krátkého jména, s avatarem podle jeho ID, a pod tím co odejde', async () => {
  const card = await show(limit({ customer: known }));

  expect(textsOf(card)).toEqual([QUESTION, 'H', 'Pro Horákovou', MESSAGE, ...CHOICES]);
  expect(avatarOf(card)?.props.accessibilityLabel).toBe('Horáková');
});

it('čtečka přečte komu, kudy a co ve stejném pořadí jako oko a avatar neřekne zvlášť', async () => {
  const card = await show(limit({ customer: known, channel: 'sms' }));
  const heard = visibleToReaderOf(card).flatMap((node) => node.props.accessibilityLabel ?? (node.type === 'Text' ? node.children : []));

  expect(heard.indexOf('Pro Horákovou')).toBeLessThan(heard.indexOf('SMS'));
  expect(heard.indexOf('SMS')).toBeLessThan(heard.indexOf(MESSAGE));
  expect(heard).not.toContain('Horáková');
});

it('bez tvarů jména věta tvar nepotřebuje: celé jméno stojí samo za popiskem, nic se neskloňuje', async () => {
  const card = await show(limit({ customer: noForms }));

  expect(textsOf(card)).toContain('Pro zákazníka · Jana Horáková');
});

it('bez tvarů jména čtečka dostane čárku místo tečky, oddělovač nečte', async () => {
  const card = await show(limit({ customer: noForms }));

  expect(spokenOf(card)).toContain('Pro zákazníka, Jana Horáková');
  expect(spokenOf(card).some((label) => String(label).includes('·'))).toBe(false);
});

it('jen identifikátor: karta ukáže číslo, avatar je jen barva', async () => {
  const card = await show(limit({ customer: onlyIdentifier }));

  expect(textsOf(card)).toEqual([QUESTION, 'Pro zákazníka · +420603118427', MESSAGE, ...CHOICES]);
  expect(avatarOf(card)?.props.accessibilityLabel).toBe('+420603118427');
});

it('místnost bez člověka: neznámý ze skrytého čísla', async () => {
  const card = await show(limit());

  expect(textsOf(card)).toContain('Pro zákazníka · Skryté číslo');
  expect(avatarOf(card)?.props.accessibilityLabel).toBe('Skryté číslo');
});

it('bez `room_id` není koho ukázat: zůstane popisek a text, žádný avatar', async () => {
  const card = await show(limit({ room: null }));

  expect(textsOf(card)).toEqual([QUESTION, 'Pro zákazníka', MESSAGE, 'Poslat i tak', 'Neposílat']);
  expect(avatarOf(card)).toBeUndefined();
});

it('bez `room_id` s kanálem řekne kanál v popisku, bez textu karta není', async () => {
  const withText = await show(limit({ room: null, channel: 'sms' }));
  const withoutText = await show(limit({ room: null, channel: 'sms', text: '' }));

  expect(textsOf(withText)).toContain('Pro zákazníka · SMS');
  expect(spokenOf(withText)).toContain('Pro zákazníka, SMS');
  expect(spokenOf(withText).some((label) => String(label).includes('·'))).toBe(false);
  expect(textsOf(withoutText)).toEqual([QUESTION, 'Poslat i tak', 'Neposílat']);
});

it('kanál se slovem a ikonou z registru pod jménem, nad textem', async () => {
  const card = await show(limit({ customer: known, channel: 'sms' }));

  expect(textsOf(card)).toEqual([QUESTION, 'H', 'Pro Horákovou', 'SMS', MESSAGE, ...CHOICES]);
  expect(byType(card, 'Icon').map((icon) => icon.props.name)).toContain('chatText');
});

it('e-mail má vedle popisku obálku', async () => {
  const card = await show(limit({ customer: known, channel: 'email' }));

  expect(byType(card, 'Icon').map((icon) => icon.props.name)).toContain('email');
  expect(textsOf(card)).toContain('e-mail');
  expect(spokenOf(card)).toContain('e-mail');
});

it.each([
  ['karta založená dřív kanál nemá', undefined],
  ['kanál, který aplikace nezná, se vynechá', 'holub'],
])('%s: řádek kanálu není, nic nespadne', async (_case, channel) => {
  const card = await show(limit({ customer: known, ...(channel === undefined ? {} : { channel }) }));

  expect(textsOf(card)).toEqual([QUESTION, 'H', 'Pro Horákovou', MESSAGE, ...CHOICES]);
});

it('bez textu zprávy, ale s místností karta řekne aspoň komu to je', async () => {
  const card = await show(limit({ customer: known, channel: 'sms', text: '' }));

  expect(textsOf(card)).toEqual([QUESTION, 'H', 'Pro Horákovou', 'SMS', ...CHOICES]);
});

it('adresa stojí pod názvem kanálu: číslo u SMS, e-mail u e-mailu; čtečka ji řekne za kanálem', async () => {
  const sms = await show(limit({ customer: known, channel: 'sms', recipient: { address: '+420603118427' } }));
  const email = await show(limit({ customer: known, channel: 'email', recipient: { address: 'jana@example.cz' } }));

  expect(textsOf(sms)).toEqual([QUESTION, 'H', 'Pro Horákovou', 'SMS', '+420 603 118 427', MESSAGE, ...CHOICES]);
  expect(spokenOf(sms)).toContain('SMS, +420 603 118 427');
  expect(textsOf(email)).toContain('jana@example.cz');
  expect(spokenOf(email)).toContain('e-mail, jana@example.cz');
});

it('příjemce jiný než zákazník (kontaktní osoba): adresa stojí pod jeho jménem, ne pod jménem zákazníka', async () => {
  const card = await show(limit({ customer: known, channel: 'sms', recipient: { address: '+420777111222', name: 'Pavel Novák' } }));

  expect(textsOf(card)).toContain('Pavel Novák, +420 777 111 222');
  expect(spokenOf(card)).toContain('SMS, Pavel Novák, +420 777 111 222');
});

it('kanál bez adresy (starší karta, člověk bez kontaktu, kam zpráva nepůjde): jen řádek kanálu', async () => {
  const card = await show(limit({ customer: known, channel: 'sms' }));

  expect(textsOf(card)).toEqual([QUESTION, 'H', 'Pro Horákovou', 'SMS', MESSAGE, ...CHOICES]);
});

it('adresa bez kanálu, který aplikace zná, se neukáže: nevíme, co to je', async () => {
  const unknown = await show(limit({ customer: known, channel: 'holub', recipient: { address: 'Louka 1' } }));
  const missing = await show(limit({ customer: known, recipient: { address: 'Louka 1' } }));

  expect(textsOf(unknown)).not.toContain('Louka 1');
  expect(textsOf(missing)).not.toContain('Louka 1');
});
