import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CustomerMessage, OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Karta „Můžu to poslat?“ (#801): řemeslník vidí, na co Bára odpovídá, a kudy odpověď teď odejde (#788). */

const NOW = new Date(2026, 10, 8, 16, 0);

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(NOW);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const SENTENCE = 'Zákazníkovi bych odpověděla takhle. Můžu to poslat?';
const REPLY = 'Dobrý den, v pátek v osm to stihnu.';
const WORDS = 'Stihli byste to ještě tenhle týden?';

const said = (over: Partial<CustomerMessage> = {}): CustomerMessage => ({
  customer: 'Jana Horáková',
  customer_short: 'Horáková',
  text: WORDS,
  truncated: false,
  channel: 'storefront',
  received_at: new Date(2026, 10, 8, 11, 2).toISOString(),
  ...over,
});

/** Karta z výpisu; `customer_message` a `recipient` jen když je server pošle (jinak pole chybí). */
const reply = (message?: CustomerMessage, recipient?: OpenProposal['recipient']): OpenProposal => ({
  id: 'p-reply',
  type: 'approval',
  status: 'pending',
  payload: { text: SENTENCE, command: { type: 'customer_reply', input: { initiated_by: 'reply', reply: { text: REPLY }, reply_to_input_id: 'i-1' } } },
  appointments: [],
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-08T11:03:00Z',
  room_id: null,
  turn_id: null,
  ...(message ? { customer_message: message } : {}),
  ...(recipient ? { recipient } : {}),
});

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

type Card = Awaited<ReturnType<typeof showCard>>;

/** Co místo napsaného řekne čtečka. */
const labelsOf = (card: Card): string[] => labelledOf(card).map((node) => String(node.props.accessibilityLabel));

it('nad návrhem Báry je vidět, kdo, kudy a kdy napsal a co', async () => {
  const card = await showCard(reply(said()));
  const shown = textsOf(card);

  expect(shown).toContain('„Stihli byste to ještě tenhle týden?“');
  expect(shown.some((text) => text.startsWith('Horáková · ') && text.endsWith('dnes 11:02'))).toBe(true);
  expect(shown.indexOf('„Stihli byste to ještě tenhle týden?“')).toBeLessThan(shown.indexOf(REPLY));
});

it('slova zákazníka a návrh Báry se nepletou: návrh má vlastní nadpis a čtečka řekne, co napsal zákazník', async () => {
  const card = await showCard(reply(said()));

  expect(textsOf(card)).toContain('Moje odpověď');
  expect(labelsOf(card).some((label) => label.startsWith('Zákazník napsal, Horáková, '))).toBe(true);
});

it('zkrácenou zprávu čtečka ohlásí jako na kartě předání', async () => {
  const card = await showCard(reply(said({ text: 'Stihli byste', truncated: true })));

  expect(textsOf(card)).toContain('„Stihli byste…“');
  expect(labelsOf(card)).toContain('„Stihli byste“. Zpráva je zkrácená, celá je v historii.');
});

it('bez dohledatelné zprávy zůstane karta jako dřív', async () => {
  const card = await showCard(reply());

  expect(textsOf(card)).toEqual(expect.arrayContaining([SENTENCE, 'Pro zákazníka', REPLY]));
  expect(textsOf(card)).not.toContain('Moje odpověď');
  expect(labelsOf(card).some((label) => label.startsWith('Zákazník napsal'))).toBe(false);
});

it('souhlas odešle přesně volbu z výpisu, ať je zpráva zákazníka vidět, nebo ne', async () => {
  const chosen: ProposalChoice[] = [];
  const card = await showCard(reply(said()), (_proposal, choice) => chosen.push(choice));
  await tap(buttonNamed(card, 'Schválit'));
  const answers: unknown[] = [];
  await chosen[0]?.send({ answer: async (answer) => answers.push(answer), confirmCancel: async () => undefined }, { 'Idempotency-Key': 'k' } as never);

  expect(answers).toEqual([{ decision: 'approve' }]);
});

it('zpráva proti dohodě „sama nepiš“ se ptá jen na tuhle jednu: „Poslat tuhle“ a „Neposílat“, odpovědi z výpisu beze změny (#2537)', async () => {
  const base = reply();
  const released: OpenProposal = { ...base, payload: { ...base.payload, command: { type: 'customer_reply', input: { initiated_by: 'tradesman', reply: { text: REPLY, released: true }, reply_to_input_id: null, content: 'own_text' } } } } as OpenProposal;
  const chosen: ProposalChoice[] = [];
  const card = await showCard(released, (_proposal, choice) => chosen.push(choice));
  const shown = textsOf(card);

  expect(shown).toContain(REPLY);
  expect(shown).toContain('Neposílat');
  expect(shown).not.toContain('Schválit');

  await tap(buttonNamed(card, 'Poslat tuhle'));
  await tap(buttonNamed(card, 'Neposílat'));
  const answers: unknown[] = [];
  for (const choice of chosen) await choice.send({ answer: async (answer) => answers.push(answer), confirmCancel: async () => undefined }, { 'Idempotency-Key': 'k' } as never);

  expect(answers).toEqual([{ decision: 'approve' }, { decision: 'decline' }]);
});

it('odpověď na SMS ukáže kanál a číslo pod názvem kanálu, před textem zprávy', async () => {
  const card = await showCard(reply(said(), { channel: 'sms', address: '+420 731 000 111' }));
  const shown = textsOf(card);

  expect(shown).toContain('SMS');
  expect(shown).toContain('+420 731 000 111');
  expect(shown.indexOf('SMS')).toBeLessThan(shown.indexOf(REPLY));
  expect(labelsOf(card)).toContain('SMS, +420 731 000 111');
});

it('odpověď e-mailem ukáže e-mail a jeho adresu; kontaktní osoba se jménem před adresou', async () => {
  const email = await showCard(reply(said(), { channel: 'email', address: 'jan@example.cz' }));
  const contact = await showCard(reply(said(), { channel: 'sms', address: '+420 731 000 333', name: 'Eva Nováková' }));

  expect(textsOf(email)).toEqual(expect.arrayContaining(['e-mail', 'jan@example.cz']));
  expect(textsOf(contact)).toContain('Eva Nováková, +420 731 000 333');
});

it('kanál bez adresy má jen řádek kanálu', async () => {
  const card = await showCard(reply(said(), { channel: 'storefront' }));

  expect(textsOf(card)).toContain('výloha');
});

it('tam, kam odpověď teď nepůjde, server nic neposílá a karta kanál nemá; neznámý kanál se vynechá', async () => {
  const none = await showCard(reply(said()));
  const unknown = await showCard(reply(said(), { channel: 'holub', address: 'Louka 1' }));

  for (const card of [none, unknown]) {
    expect(textsOf(card)).not.toContain('SMS');
    expect(textsOf(card)).not.toContain('Louka 1');
    expect(textsOf(card)).toContain(REPLY);
  }
});
