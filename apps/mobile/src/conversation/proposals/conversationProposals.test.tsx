import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '../../testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '../../testSupport/renderNative';
import { conversationProposals, faceOf, isKnownProposal, ProposalCard, type ProposalState } from './conversationProposals';
import { choicesFrom, type OpenProposal, type ProposalChoice, type ProposalFace } from './proposalModule';

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../testSupport/nativeMock')).svgMock);
vi.mock('../../ui/icon/Icon', async () => (await import('../../testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, appointments: [] as OpenProposal['appointments'] } as const;

const question = (payload: Extract<OpenProposal, { type: 'question' }>['payload'], options: readonly string[]): OpenProposal => ({
  ...base,
  id: 'p-1',
  type: 'question',
  payload,
  answer_options: options.map((option) => ({ option })),
});
const approval = (payload: Extract<OpenProposal, { type: 'approval' }>['payload']): OpenProposal => ({ ...base, id: 'p-2', type: 'approval', payload, answer_options: [{ decision: 'approve' }, { decision: 'decline' }] });
const labels = (face: ProposalFace | null) => ({ approval: face?.approval?.label, replies: face?.replies.map(({ label }) => label) });

it('modul registrovaný jen v testu složí kartu a jádro se kvůli němu nemění', async () => {
  const poll = { ...base, id: 'p-poll', type: 'poll', payload: {}, answer_options: [{ vote: 'yes' }] } as unknown as OpenProposal;
  const pollModule = (proposal: OpenProposal): ProposalFace => ({ sentence: `Anketa ${proposal.id}`, replies: choicesFrom(proposal.answer_options, () => 'Ano').replies });

  const face = faceOf(poll, { ...conversationProposals, poll: pollModule });

  expect(face?.sentence).toBe('Anketa p-poll');
  expect(labels(face).replies).toEqual(['Ano']);
  expect(faceOf(poll)).toBeNull();
  expect(isKnownProposal(poll)).toBe(false);
});

it('možnost, kterou aplikace nezná (novější server), se neukáže', () => {
  const face = faceOf(question({ kind: 'appointment_request', appointment_id: 'a', version: 1 }, ['confirm', 'teleport']));

  expect(labels(face)).toEqual({ approval: 'Potvrdit', replies: [] });
});

it('otázka větou má pod sebou možnosti tak, jak je parťák napsal, a žádnou kartu', () => {
  const face = faceOf(question({ kind: 'text', text: 'Dám mu devět, nebo čtyři?', options: ['V devět.', 'Ve čtyři.'] }, ['V devět.', 'Ve čtyři.']));

  expect(face?.sentence).toBe('Dám mu devět, nebo čtyři?');
  expect(face?.widget).toBeUndefined();
  expect(labels(face)).toEqual({ approval: undefined, replies: ['V devět.', 'Ve čtyři.'] });
});

it('předání bez možností je jen věta, nic se neťuká', async () => {
  const proposal = question({ kind: 'handoff', reason: 'retries_exhausted', after_input_id: null, last_input_id: 'i', pending_tools: [], customer_notified: true }, []);

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} />);

  expect(textsOf(card)).toEqual(['Tady si nevím rady a potřebuju tebe.']);
});

it.each([
  ['appointment_collision', 'Dva zákazníci chtějí stejný čas. Navrhuju ho nechat prvnímu a druhému nabídnout jiný.'],
  ['appointment_offer_collision', 'Zákazník chce čas, který jsi už nabídl někomu jinému. Navrhuju nechat platit tvoji nabídku a jemu nabídnout jiný.'],
] as const)('srážka %s řekne svou větu, jiné časy v UTC neukáže očima ani čtečce a přijetí je schválení', async (kind, sentence) => {
  const proposal = question(
    { kind, appointment_id: 'a', version: 1, kept_appointment_id: 'b', kept_version: 1, alternatives: [{ starts_at: '2026-11-11T11:00:00+00:00', ends_at: '2026-11-11T12:00:00+00:00' }] },
    ['accept', 'decline'],
  );
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} />);

  expect(textsOf(card)).toEqual(expect.arrayContaining([sentence, 'Stejný čas']));
  expect(textsOf(card).join(' ')).not.toMatch(/\d:\d\d/);
  expect(labelledOf(card).map((node) => node.props.accessibilityLabel).join(' ')).not.toMatch(/listopadu|\d:\d\d/);
  expect(buttonNamed(card, 'Rozhodnu sám.')).toBeDefined();
  await tap(buttonNamed(card, 'Souhlasím'));
  expect(onChoose.mock.calls[0]?.[1].label).toBe('Souhlasím');
});

it('příkaz bez věty složí větu aplikace; bez věty i známého příkazu se karta přeskočí', () => {
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm' } } }))?.sentence).toBe('Nevím, jestli zpráva došla. Poslat ji znovu?');
  expect(faceOf(approval({ command: { type: 'resend_message', input: { message_id: 'm', reason: 'expired' } } }))?.sentence).toBe('Zpráva neodešla včas. Poslat ji i tak?');
  expect(faceOf(approval({ command: { type: 'neznamy', input: [] } }))).toBeNull();
});

it('neznámý příkaz s větou návrhu se ukáže jen s větou, bez obsahu', () => {
  const face = faceOf(approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }));

  expect(face?.sentence).toBe('Změnit cenu?');
  expect(labels(face)).toEqual({ approval: 'Schválit', replies: ['Ještě ne.'] });
});

it('nabídka zrušení přidá větu k té, kterou návrh už má', () => {
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true, status: 'cancel_offered' };

  expect(faceOf(proposal)?.note).toBe('Tohle se musí potvrdit podpisem v telefonu a ten aplikace zatím neumí. Čeká to na tebe už přes den. Mám to zrušit?');
});

it('vypnuté schválení ťuknutí nepustí', async () => {
  const onChoose = vi.fn();
  const proposal: OpenProposal = { ...approval({ text: 'Změnit cenu?', command: { type: 'neznamy', input: {} } }), requires_signature: true };

  const card = await renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} />);
  await tap(buttonNamed(card, 'Schválit'));

  expect(onChoose).not.toHaveBeenCalled();
});

it('chyba volby se ukáže a čtečka ji ohlásí', async () => {
  const proposal = question({ kind: 'text', text: 'Dobře?', options: ['Jo.'] }, ['Jo.']);

  const card = await renderNative(<ProposalCard proposal={proposal} state={{ ...idle, failure: 'Nejde to.' }} arriving={false} onChoose={() => undefined} />);

  expect(textsOf(card)).toContain('Nejde to.');
  expect(nativeSystem.announcements).toEqual(['Nejde to.']);
});
