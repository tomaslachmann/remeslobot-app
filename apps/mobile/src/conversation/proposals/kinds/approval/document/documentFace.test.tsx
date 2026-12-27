import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CardLine } from '@/conversation/proposals/lines/cardLines';
import type { OpenProposal, ProposalAnswer, ProposalChoice, ProposalOf } from '@/conversation/proposals/proposalModule';
import { SignatureSheet } from '@/conversation/proposals/signature/SignatureSheet';
import { quoteProposal, resendDocumentProposal } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Karty „Poslat nabídku?“ a „Poslat znovu?“ (#1532): položky a součet, které řemeslník podepíše a které ukáže i potvrzovací list. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

type Card = Awaited<ReturnType<typeof showCard>>;

const spaced = (text: string) => text.replaceAll('\u00a0', ' ');
const shownOf = (card: Card) => textsOf(card).map(spaced);
const approveOf = (card: Card) => buttonNamed(card, 'Schválit');

/** Návrh s jiným náhledem; zbytek vstupu zůstane jako ze serveru. */
function withPreview(proposal: ProposalOf<'approval'>, change: (preview: ProposalAnswer) => ProposalAnswer): ProposalOf<'approval'> {
  const { type, input } = proposal.payload.command as { type: string; input: ProposalAnswer };

  return { ...proposal, payload: { ...proposal.payload, command: { type, input: { ...input, preview: change(input.preview as ProposalAnswer) } } } };
}

it('karta nabídky ukáže položky s množstvím, cenou a sazbou, rekapitulaci a cenu, a čtečka počet položek a cenu', async () => {
  const card = await showCard(quoteProposal());
  const shown = shownOf(card);

  for (const text of ['Pokládka vinylu', '20 m² × 350 Kč · DPH 21 %', '8 470 Kč', 'Doprava', '1 paušál × 500 Kč · DPH 21 %', '605 Kč', 'DPH 21 %', 'základ 7 500 Kč', '1 575 Kč', 'Cena nabídky', '9 075 Kč']) {
    expect(shown).toContain(text);
  }
  expect(shown.indexOf('Pokládka vinylu')).toBeLessThan(shown.indexOf('Cena nabídky'));
  const labels = labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel)));
  expect(labels).toContain('Ke schválení: Nabídka pro Jana Nováková, +420 777 000 111, 2 položky, cena 9 075 Kč');
});

it('karta nabídky se schvaluje podpisem zařízení; karta s odhadem sazby je označená a schválení vypnuté s důvodem', async () => {
  const onChoose = vi.fn();
  await tap(approveOf(await showCard(quoteProposal(), onChoose)));
  expect(onChoose).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ label: 'Schválit', signed: true }));

  const estimated = await showCard(quoteProposal({ estimated: true }));
  expect(shownOf(estimated)).toContain('20 m² × 350 Kč · DPH 21 % · sazba je odhad');
  expect(approveOf(estimated)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(approveOf(estimated)?.props.accessibilityHint).toBe('U položky je sazba DPH jen odhad. Než nabídku pošleš, potvrď sazbu.');
});

it('karta opětovného poslání ukáže položky a částku dokladu a schvaluje se bez podpisu', async () => {
  const onChoose = vi.fn();
  const card = await showCard(resendDocumentProposal(), onChoose);

  expect(shownOf(card)).toEqual(expect.arrayContaining(['Pokládka vinylu', 'Doprava', 'Částka dokladu', '9 075 Kč']));
  await tap(approveOf(card));
  expect(onChoose).toHaveBeenCalledWith(expect.anything(), expect.not.objectContaining({ signed: true }));
});

it.each([
  ['bez položek', (preview: ProposalAnswer) => ({ ...preview, lines: [] })],
  ['položka bez částky', (preview: ProposalAnswer) => ({ ...preview, lines: [{ name: 'Práce', quantity: '1', unit: 'piece', unit_price: 100, vat_rate_bp: 2100 }] })],
  ['karta starého tvaru bez náhledu', (preview: ProposalAnswer) => ({ unsent: preview.unsent })],
  ['bez částky k úhradě', (preview: ProposalAnswer) => ({ ...preview, payable: null })],
])('náhled, který aplikace nepřečte (%s), nic neukáže napůl a schválit nejde', async (_, change) => {
  const card = await showCard(withPreview(quoteProposal(), change));

  expect(shownOf(card)).not.toContain('Cena nabídky');
  expect(shownOf(card)).toContain('Položky na kartě nejdou přečíst, proto ji teď nejde schválit. Dej mi vědět.');
  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: true });
});

it('potvrzovací list před podpisem ukáže totéž co karta: větu, položky a cenu, a „Podepsat a schválit“', async () => {
  const sheet = await renderNative(<SignatureSheet proposal={quoteProposal()} reader={null} method="faceId" onConfirm={() => undefined} onClose={() => undefined} />);
  const shown = shownOf(sheet);

  expect(shown).toEqual(expect.arrayContaining(['Pokládka vinylu', 'Doprava', 'Cena nabídky', '9 075 Kč', 'Potvrdíš přesně to, co tu vidíš. Telefon se zeptá na Face ID nebo kód.']));
  expect(buttonNamed(sheet, 'Potvrdit a schválit')).toBeDefined();
});

const quoteMessage = 'Posílám vám nabídku k zakázce „Pokládka vinylu v obýváku“ na 9 075 Kč s DPH, platí do 27. prosince. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]';
const invoiceMessage = 'Posílám vám fakturu na 9 075 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: [odkaz do portálu]';

it('karta nabídky i opětovného poslání ukáže znění zprávy, která zákazníkovi odejde, přesně jak ho dal server', async () => {
  expect(shownOf(await showCard(quoteProposal()))).toEqual(expect.arrayContaining(['Zpráva zákazníkovi', quoteMessage]));
  expect(shownOf(await showCard(resendDocumentProposal()))).toEqual(expect.arrayContaining(['Zpráva zákazníkovi', invoiceMessage]));
});

it('znění zprávy ukáže i potvrzovací list před podpisem', async () => {
  const sheet = await renderNative(<SignatureSheet proposal={quoteProposal()} reader={null} method="faceId" onConfirm={() => undefined} onClose={() => undefined} />);

  expect(shownOf(sheet)).toEqual(expect.arrayContaining(['Zpráva zákazníkovi', quoteMessage]));
});

it.each([
  ['bez znění (karta staršího tvaru)', (preview: ProposalAnswer) => Object.fromEntries(Object.entries(preview).filter(([key]) => key !== 'message'))],
  ['znění null (zpráva bez kanálu neodejde)', (preview: ProposalAnswer) => ({ ...preview, message: null })],
  ['prázdné znění', (preview: ProposalAnswer) => ({ ...preview, message: '' })],
])('%s: karta nadpis zprávy ani prázdné místo neukáže a schválit jde', async (_, change) => {
  const card = await showCard(withPreview(quoteProposal(), change));

  expect(shownOf(card)).not.toContain('Zpráva zákazníkovi');
  expect(shownOf(card)).toContain('Cena nabídky');
  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: false });
});

it('součet je v kartě jednou: celý náhled neopakuje „Celkem“, když je stejné jako cena nabídky', async () => {
  const card = await showCard(quoteProposal());
  await tap(buttonNamed(card, 'Celý náhled'));
  const shown = shownOf(card);

  expect(shown).toEqual(expect.arrayContaining(['Základ', 'DPH celkem']));
  expect(shown).not.toContain('Celkem');
  expect(shown.filter((text) => text === '9 075 Kč')).toHaveLength(1);
});

type Revise = (proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[]) => Promise<boolean> | false;

const showEditable = (proposal: OpenProposal, revise: Revise) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={() => undefined} onReviseLines={revise} onOpenRoom={() => undefined} />);
const rowOf = (card: TestInstance, name: string) => byType(card, 'Pressable').find((node) => String(node.props.accessibilityLabel).startsWith(name));
const priceField = (card: TestInstance) => byType(card, 'TextInput').find((node) => node.props.accessibilityLabel === 'Cena za jednotku v Kč');

it('položku karty nabídky jde přepsat jako na faktuře: odejdou všechny položky v haléřích s verzí nabídky z karty (#1536)', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await showEditable(quoteProposal(), revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await act(async () => priceField(card)?.props.onChangeText('400'));
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise).toHaveBeenCalledWith(expect.objectContaining({ id: 'p-quote' }), 1, [
    { name: 'Pokládka vinylu', quantity: '20.0000', unit: 'square_metre', unit_price: 40000, vat_code: 'standard' },
    { name: 'Doprava', quantity: '1.0000', unit: 'lump_sum', unit_price: 50000, vat_code: 'standard' },
  ]);
});

/** Nabídka se slevou 10 % na pokládku (#2444): řádek slevy poslal server hned pod položku. */
const discountedQuote = () =>
  withPreview(quoteProposal(), (preview) => {
    const [first, ...rest] = preview.lines as ProposalAnswer[];

    return { ...preview, lines: [first, { name: 'Sleva 10 % – Pokládka vinylu', quantity: '1.000', unit: 'lump_sum', unit_price: -70000, vat_code: 'standard', vat_rate_bp: 2100, vat_estimated: false, total: -84700, discount: true }, ...rest] };
  });

it('řádek slevy karta ukáže s částkou se znaménkem minus, ale upravit ho nejde a mezi položky se nepočítá (#2444)', async () => {
  const card = await showEditable(discountedQuote(), vi.fn<Revise>(async () => true));
  const shown = shownOf(card);

  expect(shown).toEqual(expect.arrayContaining(['Sleva 10 % – Pokládka vinylu', 'DPH 21 %', '−847 Kč']));
  expect(shown).not.toContain('1 paušál × −700 Kč · DPH 21 %');
  expect(shown.indexOf('Pokládka vinylu')).toBeLessThan(shown.indexOf('Sleva 10 % – Pokládka vinylu'));
  expect(shown.indexOf('Sleva 10 % – Pokládka vinylu')).toBeLessThan(shown.indexOf('Doprava'));
  expect(rowOf(card, 'Sleva 10 %')?.props.onPress).toBeUndefined();
  expect(rowOf(card, 'Pokládka vinylu')?.props.onPress).toBeDefined();
  expect(labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel)))).toContain('Ke schválení: Nabídka pro Jana Nováková, +420 777 000 111, 2 položky, cena 9 075 Kč');
});

it('úprava položky pod řádkem slevy pošle jen položky, řádek slevy ne (#2444)', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await showEditable(discountedQuote(), revise);

  await tap(rowOf(card, 'Doprava'));
  await act(async () => priceField(card)?.props.onChangeText('600'));
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise).toHaveBeenCalledWith(expect.objectContaining({ id: 'p-quote' }), 1, [
    { name: 'Pokládka vinylu', quantity: '20.0000', unit: 'square_metre', unit_price: 35000, vat_code: 'standard' },
    { name: 'Doprava', quantity: '1.0000', unit: 'lump_sum', unit_price: 60000, vat_code: 'standard' },
  ]);
});

it('karta opětovného poslání položky upravit nedovolí: položka není k ťuknutí a pole nemá', async () => {
  const card = await showEditable(resendDocumentProposal(), vi.fn<Revise>(async () => true));

  expect(shownOf(card)).toContain('Pokládka vinylu');
  expect(rowOf(card, 'Pokládka vinylu')?.props.onPress).toBeUndefined();
  expect(priceField(card)).toBeUndefined();
});
