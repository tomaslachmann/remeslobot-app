import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { cancelCard, offerCard, rescheduleCard, withSteps } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Karta termínu od řemeslníka (#1600): komu, čas a zpráva, než ji řemeslník ťukne. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const spaced = (text: string) => text.replaceAll(' ', ' ');

it('nabídka: komu, nabízený čas s druhem a zpráva s podpisem řemeslníka celá', async () => {
  const card = await showCard(offerCard());
  const shown = textsOf(card).map(spaced);

  expect(shown).toEqual(expect.arrayContaining(['Pro Horákovou', 'st 25. 11. · 9:00–10:00']));
  expect(shown.some((text) => text.startsWith('Dobrý den, mohl bych přijet ve středu 25. listopadu v 9:00') && text.endsWith('\n\nJan Hájek, Hájek podlahy'))).toBe(true);
  expect(labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel))).some((label) => label.startsWith('Nabízený čas · zaměření'))).toBe(true);
});

it('přesun: ukáže původní i nový čas a zprávu', async () => {
  const card = await showCard(rescheduleCard());
  const shown = textsOf(card).map(spaced);
  const labels = labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel)));

  expect(shown).toEqual(expect.arrayContaining(['po 23. 11. · 9:00–10:00', 'čt 26. 11. · 13:00–14:00']));
  expect(shown.indexOf('po 23. 11. · 9:00–10:00')).toBeLessThan(shown.indexOf('čt 26. 11. · 13:00–14:00'));
  expect(labels.some((label) => label.startsWith('Původní čas'))).toBe(true);
  expect(labels.some((label) => label.startsWith('Nový čas'))).toBe(true);
  expect(shown.some((text) => text.includes('Jan Hájek, Hájek podlahy'))).toBe(true);
});

it('přesun bez původního času z kontraktu ukáže jen nový čas', async () => {
  const steps: ProposalAnswer[] = [
    { type: 'propose_appointment_time', input: { appointment_id: 'a-1', version: 2, parts: [{ starts_at: '2026-11-26T13:00:00+01:00', ends_at: '2026-11-26T14:00:00+01:00' }] } },
  ];
  const shown = textsOf(await showCard(withSteps(rescheduleCard(), steps))).map(spaced);

  expect(shown).toContain('čt 26. 11. · 13:00–14:00');
  expect(shown.some((text) => text.startsWith('po 23. 11.'))).toBe(false);
});

it('zrušení: komu, čas rušeného termínu a zpráva', async () => {
  const card = await showCard(cancelCard());
  const shown = textsOf(card).map(spaced);

  expect(shown).toEqual(expect.arrayContaining(['Pro Horákovou', 'po 23. 11. · 9:00–10:00']));
  expect(shown.some((text) => text.startsWith('Dobrý den, termín v pondělí musím zrušit'))).toBe(true);
  expect(labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel))).some((label) => label.startsWith('Rušený termín'))).toBe(true);
});

it('nečitelný čas rušeného termínu se neukáže napůl, zpráva zůstane', async () => {
  const steps: ProposalAnswer[] = [
    { type: 'cancel_for_tradesman', input: { appointment_id: 'a-1', version: 2, previous_parts: [{ starts_at: 'x' }] } },
    { type: 'ended_time_message', input: { appointment_id: 'a-1', text: 'Dobrý den' } },
  ];
  const shown = textsOf(await showCard(withSteps(cancelCard(), steps)));

  expect(shown).toContain('Dobrý den');
  expect(shown.some((text) => text.includes('·'))).toBe(false);
});

it('řetěz s kroky, kterým karta nerozumí, zůstane jen větou a lze schválit', async () => {
  const proposal = offerCard();
  const shown = textsOf(await showCard(withSteps(proposal, [{ type: 'something_new', input: { a: 1 } }])));

  expect(shown).toContain(proposal.payload.text);
  expect(shown).not.toContain('Pro Horákovou');
});

it('nečitelný čas se neukáže napůl, zpráva zůstane', async () => {
  const proposal = offerCard();
  const steps: ProposalAnswer[] = [
    { type: 'hold_for_customer', input: { kind: 'survey', parts: [{ starts_at: 'x' }] } },
    { type: 'offered_time_message', input: { text: 'Dobrý den' } },
  ];
  const shown = textsOf(await showCard(withSteps(proposal, steps)));

  expect(shown).toContain('Dobrý den');
  expect(shown.some((text) => text.includes('Nabízený čas'))).toBe(false);
});

it('schválení a odmítnutí odešle volby z výpisu bez podpisu', async () => {
  const chosen: ProposalChoice[] = [];
  const card = await showCard(offerCard(), (_proposal, choice) => chosen.push(choice));
  await tap(buttonNamed(card, 'Schválit'));

  expect(chosen).toHaveLength(1);
  expect(chosen[0]?.label).toBe('Schválit');
  expect(buttonNamed(card, 'Ještě ne.')).toBeDefined();
});

it('zpráva z mezer se neukáže jako prázdný blok a předloha `draft` se neukáže nikdy', async () => {
  const blank = textsOf(await showCard(withSteps(offerCard(), [{ type: 'offered_time_message', input: { text: '  \n ' } }])));
  const shown = textsOf(await showCard(offerCard()));

  expect(blank.some((text) => text.trim() === '')).toBe(false);
  expect(blank).not.toContain('  \n ');
  expect(shown.some((text) => text.includes('{time:1}'))).toBe(false);
});
