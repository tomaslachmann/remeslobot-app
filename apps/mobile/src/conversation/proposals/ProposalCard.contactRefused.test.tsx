import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { TestInstance } from 'test-renderer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { approval, notice, question } from '@/testSupport/proposalKinds';
import { buttonNamed, renderNative, tap, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from './conversationProposals';
import type { OpenProposal, ProposalChoice } from './proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const NOTICE = 'Novák nechce zprávy od Báry. Od tebe zpráva odejde.';
const idle: ProposalState = { busy: null, failure: null, outcome: null };
const novak = { id: 'person-1', name: 'Karel Novák', short_name: 'Novák', initial: 'N', name_forms: null, identifier: null };
const forCustomer = (proposal: OpenProposal, refused: boolean): OpenProposal => ({ ...proposal, customer: { ...novak, ...(refused ? { contact_refused: true } : {}) } });

function show(proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) {
  return renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);
}

const heardNotices = (card: TestInstance) => visibleToReaderOf(card).filter((node) => node.type === 'Text' && node.children.includes(NOTICE));

it('karta se zprávou od řemeslníka zákazníkovi se zákazem má řádek upozornění a čtečka ho přečte před schválením', async () => {
  const card = await show(forCustomer(approval('room-1'), true));

  const [line] = heardNotices(card);
  const reading = visibleToReaderOf(card);
  expect(line).toBeDefined();
  expect(reading.indexOf(line as TestInstance)).toBeLessThan(reading.indexOf(buttonNamed(card, 'Schválit') as TestInstance));
});

it('se zákazem schválení jde: ťuknutí pošle schválení jako vždy', async () => {
  const chosen: ProposalChoice[] = [];
  const card = await show(forCustomer(approval('room-1'), true), (_proposal, choice) => chosen.push(choice));

  await tap(buttonNamed(card, 'Schválit'));

  expect(chosen.map((choice) => choice.answer)).toEqual([{ decision: 'approve' }]);
});

it.each([
  ['odpověď Báry zákazníkovi, který napsal sám (odejde od Báry)', 'reply'],
  ['zpráva zahájená Bárou, kterou zákaz na serveru zastaví', 'assistant'],
])('%s: řádek není, i když zákazník zákaz má', async (_origin, initiatedBy) => {
  const card = await show(forCustomer(approval('room-1', initiatedBy), true));

  expect(heardNotices(card)).toEqual([]);
});

it('karta, jejíž příkaz nenese původ, řádek nemá (čte se defenzivně)', async () => {
  const proposal = { ...approval('room-1'), payload: { command: { type: 'customer_reply', input: { reply: { text: 'Dobrý den.' } } }, text: 'Pošlu mu tohle?' } } as OpenProposal;

  expect(heardNotices(await show(forCustomer(proposal, true)))).toEqual([]);
});

it('bez zákazu karta se zprávou zákazníkovi řádek nemá', async () => {
  const card = await show(forCustomer(approval('room-1'), false));

  expect(heardNotices(card)).toEqual([]);
});

it.each([
  ['oznámení', notice('room-1')],
  ['otázka', question('room-1')],
  ['schválení bez zprávy zákazníkovi', { ...approval('room-1'), payload: { command: { type: 'release_appointment', input: {} }, text: 'Uvolním termín?' } } as OpenProposal],
])('%s: řádek není, ani se zákazem, protože zákazníkovi nic neodejde', async (_kind, proposal) => {
  const card = await show(forCustomer(proposal, true));

  expect(heardNotices(card)).toEqual([]);
});
