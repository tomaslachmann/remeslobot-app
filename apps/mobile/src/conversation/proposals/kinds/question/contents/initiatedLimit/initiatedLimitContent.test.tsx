import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { faceOf, ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalChoice } from '@/conversation/proposals/proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const STATED = 'Strop zpráv zákazníkovi (3 za den) byl 6. listopadu plný, další jsem neposlala.';
const ASKED = `${STATED} Poslat ji i tak?`;

const card = { id: 'p-limit', type: 'question', status: 'pending', appointments: [] as OpenProposal['appointments'], free_text_field: 'text', requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null } as const;

/** Otázka, jak ji po #682 posílá server: odkaz na staženou zprávu a možnosti; text zprávy nese až karta založená po #685. */
const asked = (options: readonly string[] = ['send_anyway', 'do_not_send'], limit = 3, text?: string): OpenProposal => ({
  ...card,
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit, withdrawal: { message_id: 'm-1', attempt: 1, ...(text === undefined ? {} : { text }) } },
  answer_options: options.map((option) => ({ option })),
});

const MESSAGE = 'Dobrý den, zítra v 8:00 dorazí technik na výměnu baterie.';

const withMessage = (text = MESSAGE) => asked(undefined, undefined, text);

/** Otázka založená před #682: bez odkazu a bez možností. */
const legacy: OpenProposal = { ...card, payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3 }, answer_options: [] };

const showCard = (proposal: OpenProposal, { state = idle, onChoose = () => undefined }: { state?: ProposalState; onChoose?: (proposal: OpenProposal, choice: ProposalChoice) => void } = {}) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

it('otázka ze serveru bez textu zprávy: věta se ptá a pod ní jsou jen „Poslat i tak“ a „Neposílat“, žádné „Dobře.“', async () => {
  const shown = await showCard(asked());

  expect(textsOf(shown)).toEqual([ASKED, 'Poslat i tak', 'Neposílat']);
  expect(buttonNamed(shown, 'Dobře.')).toBeUndefined();
  for (const label of ['Poslat i tak', 'Neposílat']) expect(buttonNamed(shown, label)?.props.accessibilityRole).toBe('button');
});

it('s textem zprávy: pod otázkou je karta s tím, co odejde zákazníkovi, a pod ní obě volby', async () => {
  const shown = await showCard(withMessage());

  expect(textsOf(shown)).toEqual([ASKED, 'Pro zákazníka', MESSAGE, 'Poslat i tak', 'Neposílat']);
});

it('čtečka přečte text zprávy ve stejném pořadí jako oko: po otázce a před volbami', async () => {
  const shown = await showCard(withMessage());
  const heard = visibleToReaderOf(shown).flatMap((node) => node.props.accessibilityLabel ?? (node.type === 'Text' ? node.children : []));

  expect(heard.indexOf(`Bára: ${ASKED}`)).toBeGreaterThanOrEqual(0);
  expect(heard.indexOf(`Bára: ${ASKED}`)).toBeLessThan(heard.indexOf('Pro zákazníka'));
  expect(heard.indexOf('Pro zákazníka')).toBeLessThan(heard.indexOf(MESSAGE));
  expect(heard.indexOf(MESSAGE)).toBeLessThan(heard.indexOf('Poslat i tak'));
});

it('dlouhý text karta ukáže celý, nezkracuje ho', async () => {
  const long = 'Dobrý den, posílám souhrn práce a domluvený postup. '.repeat(30);
  const shown = await showCard(withMessage(long));
  const body = visibleToReaderOf(shown).find((node) => node.type === 'Text' && node.children.includes(long));

  expect(body).toBeDefined();
  expect(body?.props.numberOfLines).toBeUndefined();
});

it('text zprávy na volbách nic nemění: obě jsou rovnocenné a „Poslat i tak“ odešle tu svou', async () => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const proposal = withMessage();

  const shown = await showCard(proposal, { onChoose });
  expect(textsOf(shown)).toContain(MESSAGE);
  await tap(buttonNamed(shown, 'Poslat i tak'));

  expect(onChoose).toHaveBeenCalledOnce();
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Poslat i tak');
  expect(faceOf(proposal)?.approval).toBeUndefined();
  expect(faceOf(proposal)?.replies.map(({ label }) => label)).toEqual(['Poslat i tak', 'Neposílat']);
});

it('s textem zprávy během odesílání nejde ťuknout na žádnou volbu', async () => {
  const onChoose = vi.fn();

  const shown = await showCard(withMessage(), { state: { ...idle, busy: 'Poslat i tak' }, onChoose });
  expect(textsOf(shown)).toContain(MESSAGE);
  await tap(buttonNamed(shown, 'Poslat i tak'));
  await tap(buttonNamed(shown, 'Neposílat'));

  expect(onChoose).not.toHaveBeenCalled();
});

it('věta uvede výšku stropu, kterou poslal server', async () => {
  const shown = await showCard(asked(undefined, 5));

  expect(textsOf(shown)[0]).toBe(ASKED.replace('(3 za den)', '(5 za den)'));
});

it('čtečka přečte otázku před tlačítky a obě volby jsou rovnocenné, žádná není schválení', async () => {
  const shown = await showCard(asked());
  const spoken = labelledOf(shown).map((node) => node.props.accessibilityLabel);

  expect(spoken).toContain(`Bára: ${ASKED}`);
  expect(spoken.indexOf(`Bára: ${ASKED}`)).toBeLessThan(spoken.indexOf('Poslat i tak'));
  expect(spoken.indexOf('Poslat i tak')).toBeLessThan(spoken.indexOf('Neposílat'));
  expect(faceOf(asked())?.approval).toBeUndefined();
});

it.each([
  ['Poslat i tak', { option: 'send_anyway' }],
  ['Neposílat', { option: 'do_not_send' }],
])('„%s“ odešle hodnotu možnosti ze serveru', async (label, answer) => {
  const reply = faceOf(asked())?.replies.find((choice) => choice.label === label);
  const target = { answer: vi.fn(async () => undefined), confirmCancel: vi.fn(async () => undefined) };

  await reply?.send(target, { 'Idempotency-Key': 'k-1' });

  expect(target.answer).toHaveBeenCalledExactlyOnceWith(answer, { 'Idempotency-Key': 'k-1' });
});

it('tlačítka určuje server: možnost, kterou nenabídl, karta nemá, a neznámou neukáže', async () => {
  const shown = await showCard(asked(['do_not_send', 'send_later']));

  expect(textsOf(shown)).toEqual([ASKED, 'Neposílat']);
  expect(buttonNamed(shown, 'Poslat i tak')).toBeUndefined();
});

it('během odesílání „Poslat i tak“ nejde ťuknout ani znovu, ani na „Neposílat“', async () => {
  const onChoose = vi.fn();

  const shown = await showCard(asked(), { state: { ...idle, busy: 'Poslat i tak' }, onChoose });
  await tap(buttonNamed(shown, 'Poslat i tak'));
  await tap(buttonNamed(shown, 'Neposílat'));

  expect(onChoose).not.toHaveBeenCalled();
});

it('starší karta bez možností zůstává oznámením: nic poslat nenabídne, jen „Dobře.“', async () => {
  const shown = await showCard(legacy);

  expect(textsOf(shown)).toEqual([STATED, 'Dobře.']);
  expect(buttonNamed(shown, 'Poslat i tak')).toBeUndefined();
  expect(buttonNamed(shown, 'Neposílat')).toBeUndefined();
});

it('starší karta bez odpovědi vlastními slovy na serveru „Dobře.“ nenabídne, protože by ji server nepřijal', async () => {
  const shown = await showCard({ ...legacy, free_text_field: null });

  expect(textsOf(shown)).toEqual([STATED]);
  expect(buttonNamed(shown, 'Dobře.')).toBeUndefined();
});

it('strop zpráv v místnosti: pod možnostmi je „Otevřít místnost“ a vede do místnosti té zprávy', async () => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const shown = await renderNative(<ProposalCard proposal={{ ...asked(), room_id: 'r-9' }} state={idle} arriving={false} onChoose={() => undefined} onOpenRoom={onOpenRoom} />);

  expect(textsOf(shown)).toEqual([ASKED, 'Pro zákazníka · Skryté číslo', 'Poslat i tak', 'Neposílat', 'Otevřít místnost']);
  await tap(buttonNamed(shown, 'Otevřít místnost'));

  expect(onOpenRoom).toHaveBeenCalledExactlyOnceWith('r-9');
});
