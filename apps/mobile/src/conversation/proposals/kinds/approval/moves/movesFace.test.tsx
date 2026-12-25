import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { movesCard, withMoves } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Karta přesunů z nepřítomnosti (#1611): komu, co, nový čas a zpráva, než ji řemeslník ťukne. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

const spaced = (text: string) => text.replaceAll('\u00a0', ' ');

/** Řádek výčtu ve větě ze serveru; věta se kreslí po řádcích. */
const SERVER_ROW = 'Eva Kučerová (Obhlídka): teď úterý 3. 11. v 9:00, navrhnu pondělí 9. 11. v 8:00.';

const itemsOf = () => (movesCard().payload.command.input as { items: ProposalAnswer[] }).items;

it('ukáže každý termín: kdo, co, kdy ho má teď, navržený čas a zprávu zákazníkovi', async () => {
  const shown = textsOf(await showCard(movesCard())).map(spaced);

  expect(shown).toEqual(
    expect.arrayContaining([
      'Eva Kučerová · Obhlídka',
      'Teď út 3. 11. · 9:00–10:00',
      'navrhnu po 9. 11. · 8:00–9:00',
      'Napíšu: „Domluvený termín 3. listopadu potřebujeme přesunout. Nově by to šlo v pondělí 9. listopadu v 8:00. Hodí se vám to?“',
      'Jan Novák · Lišty',
      'Teď čt 5. 11. · 13:00–15:00',
      'navrhnu út 10. 11. · 8:00–10:00',
    ]),
  );
});

it('výčet ze serveru se nad kartou neopakuje, věta se dál ptá', async () => {
  const shown = textsOf(await showCard(movesCard())).map(spaced);

  expect(shown).toContain(proposalTexts.moves.sentence(2));
  expect(shown).not.toContain(SERVER_ROW);
});

it('čtečka přečte počet termínů a každý termín jednou větou s datem slovy', async () => {
  const labels = labelledOf(await showCard(movesCard())).map((node) => spaced(String(node.props.accessibilityLabel)));

  expect(labels).toContain('Ke schválení: Přesunout 2 termíny');
  expect(labels).toContain('Eva Kučerová, Obhlídka, Teď úterý 3. listopadu od 9:00 do 10:00, navrhnu pondělí 9. listopadu od 8:00 do 9:00');
});

it('jediný termín má větu i popisek pro čtečku v jednotném čísle', async () => {
  const [first] = itemsOf();
  const card = await showCard(withMoves(movesCard(), [first]));

  expect(textsOf(card).map(spaced)).toContain('Přesun termínu z času, který je teď zabraný. Domluvený termín platí, dokud zákazník nový nepotvrdí. Ke zprávě doplním, dokdy termín potvrdit. Můžu to poslat?');
  expect(labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel)))).toContain('Ke schválení: Přesunout 1 termín');
});

it('zákazník beze jména má na kartě svůj řádek', async () => {
  const [first] = itemsOf();
  const shown = textsOf(await showCard(withMoves(movesCard(), [{ ...first, customer: null }]))).map(spaced);

  expect(shown).toContain('Bez jména · Obhlídka');
});

it.each([
  ['nečitelný navržený čas', (item: ProposalAnswer): ProposalAnswer => ({ ...item, propose: { ...(item.propose as ProposalAnswer), parts: [{ starts_at: 'x' }] } })],
  ['chybějící dosavadní čas', (item: ProposalAnswer): ProposalAnswer => ({ ...item, propose: { parts: (item.propose as ProposalAnswer).parts } as ProposalAnswer })],
  ['chybějící zpráva', (item: ProposalAnswer): ProposalAnswer => ({ ...item, message: {} })],
])('%s u jednoho termínu: karta seznam neukáže napůl a zůstane celý výčet ze serveru', async (_case, broken) => {
  const [first, second] = itemsOf();
  const shown = textsOf(await showCard(withMoves(movesCard(), [first, broken(second)]))).map(spaced);

  expect(shown).toContain(SERVER_ROW);
  expect(shown).not.toContain('Eva Kučerová · Obhlídka');
});

it('schválení odešle jednu odpověď za celou kartu, odmítnout jde taky', async () => {
  const chosen: ProposalChoice[] = [];
  const card = await showCard(movesCard(), (_proposal, choice) => chosen.push(choice));
  await tap(buttonNamed(card, 'Schválit'));
  await tap(buttonNamed(card, 'Ještě ne.'));

  expect(chosen.map(({ label }) => label)).toEqual(['Schválit', 'Ještě ne.']);
});
