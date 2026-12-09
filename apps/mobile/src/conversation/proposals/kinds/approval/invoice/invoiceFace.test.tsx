import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { OpenProposal, ProposalAnswer, ProposalChoice, ProposalOf } from '@/conversation/proposals/proposalModule';
import { invoiceProposal } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Karta „Vystavit a poslat“ (#1507): co se vystaví a komu odejde, než to řemeslník podepíše. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };

const showCard = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={() => undefined} />);

type Card = Awaited<ReturnType<typeof showCard>>;

const spaced = (text: string) => text.replaceAll(' ', ' ');
const shownOf = (card: Card) => textsOf(card).map(spaced);
const labelsOf = (card: Card) => labelledOf(card).map((node) => spaced(String(node.props.accessibilityLabel)));
const approveOf = (card: Card) => buttonNamed(card, 'Schválit');

/** Náhled faktury s jinými hodnotami; zbytek vstupu zůstane jako ze serveru. */
function withPreview(change: (preview: ProposalAnswer) => ProposalAnswer, proposal = invoiceProposal()): ProposalOf<'approval'> {
  const input = proposal.payload.command.input as ProposalAnswer;

  return { ...proposal, payload: { ...proposal.payload, command: { type: 'issue_invoice', input: { ...input, preview: change(input.preview as ProposalAnswer) } } } };
}

it('karta řekne komu, kudy, jak a kdy se platí, položky s množstvím, cenou a sazbou, rekapitulaci DPH a k úhradě', async () => {
  const shown = shownOf(await showCard(invoiceProposal()));

  for (const text of ['Komu', 'Jan Novák', 'Kudy odejde', 'SMS', 'Platba', 'Převodem', 'Splatnost', '14 dní od vystavení', 'Pokládka vinylu', '24 m² × 350 Kč · DPH 12 %', '9 408 Kč', 'Lišty', '12,5 m × 40 Kč · DPH 12 %', 'Doprava', '1 paušál × 500 Kč · DPH 12 %', 'DPH 12 %', 'základ 9 400 Kč', '1 128 Kč', 'K úhradě', '10 528 Kč']) {
    expect(shown).toContain(text);
  }
  expect(shown.indexOf('Komu')).toBeLessThan(shown.indexOf('Pokládka vinylu'));
  expect(shown.indexOf('Pokládka vinylu')).toBeLessThan(shown.indexOf('K úhradě'));
});

it('čtečka přečte komu, počet položek a k úhradě', async () => {
  const labels = labelsOf(await showCard(invoiceProposal()));

  expect(labels).toContain('Ke schválení: Faktura pro Jan Novák, 3 položky, k úhradě 10 528 Kč');
  expect(labels).toContain('K úhradě 10 528 Kč');
});

it('bez odhadu sazby se schvaluje podpisem zařízení', async () => {
  const onChoose = vi.fn();
  const card = await showCard(invoiceProposal(), onChoose);

  await tap(approveOf(card));

  expect(onChoose).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ label: 'Schválit', signed: true }));
});

it('řádek s odhadem sazby je označený a schválení je vypnuté s důvodem, který karta ukáže a čtečka řekne', async () => {
  const onChoose = vi.fn();
  const card = await showCard(invoiceProposal({ estimated: true }), onChoose);
  const reason = 'U položky Pokládka vinylu je sazba DPH jen odhad.';

  expect(shownOf(card)).toContain('24 m² × 350 Kč · DPH 12 % · sazba je odhad');
  expect(shownOf(card)).toContain('12,5 m × 40 Kč · DPH 12 %');
  expect(shownOf(card)).toEqual(expect.arrayContaining(['Co brání vystavení', reason]));
  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(approveOf(card)?.props.accessibilityHint).toBe(reason);

  await tap(approveOf(card));
  await tap(buttonNamed(card, 'Ještě ne.'));

  expect(onChoose).toHaveBeenCalledTimes(1);
  expect(onChoose).toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ label: 'Ještě ne.' }));
});

it('odhad sazby vypne schválení, i kdyby ho server mezi důvody neposlal', async () => {
  const card = await showCard(withPreview((preview) => ({ ...preview, blockers: [] }), invoiceProposal({ estimated: true })));

  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(approveOf(card)?.props.accessibilityHint).toBe('U položky je sazba DPH jen odhad. Než fakturu schválíš, potvrď sazbu.');
});

it.each([
  ['customer_refused', 'Neodejde: zákazník nechce zprávy od Báry'],
  ['no_contact', 'Neodejde: u zákazníka chybí kontakt'],
  [{ code: 'customer_refused' }, 'Neodejde: zákazník nechce zprávy od Báry'],
  ['něco_nového', 'Neodejde, jen se vystaví'],
  [null, 'Neodejde, jen se vystaví'],
  [7, 'Neodejde, jen se vystaví'],
])('bez kanálu a s důvodem %j karta řekne „%s“', async (unsent, text) => {
  const card = await showCard(withPreview((preview) => ({ ...preview, unsent }), invoiceProposal({ channel: null })));

  expect(shownOf(card)).toEqual(expect.arrayContaining(['Kudy odejde', text]));
});

it('upozornění, které vystavení nebrání, karta ukáže a schválit jde', async () => {
  const warning = 'Na faktuře bude chybět údaj o zápisu v rejstříku.';
  const card = await showCard(withPreview((preview) => ({ ...preview, warnings: [{ code: 'registry_entry_missing', reason: warning }] })));

  expect(shownOf(card)).toEqual(expect.arrayContaining(['Upozornění', warning]));
  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: false });
});

const nonPayer = (preview: ProposalAnswer) => ({
  ...preview,
  lines: (preview.lines as ProposalAnswer[]).map((line) => ({ ...line, vat_code: null, vat_rate_bp: 0 })),
  recap: [{ vat_mode: 'non_payer', vat_code: null, vat_rate_bp: 0, base: 1052800, vat: 0, total: 1052800 }],
  base: 1052800,
  vat: 0,
});

it('neplátce DPH: karta neukáže sazby, rekapitulaci ani „DPH celkem“, jen částky a k úhradě', async () => {
  const card = await showCard(withPreview(nonPayer));
  const shown = shownOf(card);

  expect(shown).toContain('24 m² × 350 Kč');
  expect(shown).toContain('K úhradě');
  expect(shown.filter((text) => text.includes('DPH') || text.startsWith('základ'))).toEqual([]);
});

it.each([
  ['splatnost při vystavení (0 dní)', { due_days: 0 }, ['Splatnost', 'Při vystavení']],
  ['platba hotově bez účtu', { payment_method: 'cash', bank_account_id: null }, ['Platba', 'Hotově']],
])('%s', async (_, change, expected) => {
  const proposal = invoiceProposal();
  const input = proposal.payload.command.input as ProposalAnswer;
  const card = await showCard({ ...proposal, payload: { ...proposal.payload, command: { type: 'issue_invoice', input: { ...input, ...change } } } });

  expect(shownOf(card)).toEqual(expect.arrayContaining(expected));
});

it.each([
  ['položka bez částky', (preview: ProposalAnswer) => ({ ...preview, lines: [{ name: 'Pokládka', quantity: '1', unit: 'piece', unit_price: 100, vat_rate_bp: 2100 }] })],
  ['bez položek', (preview: ProposalAnswer) => ({ ...preview, lines: [] })],
  ['důvody v jiném tvaru', (preview: ProposalAnswer) => ({ ...preview, blockers: 'document_incomplete' })],
])('náhled, který aplikace nepřečte (%s), nic neukáže napůl a schválit nejde', async (_, change) => {
  const card = await showCard(withPreview(change));

  expect(shownOf(card)).not.toContain('K úhradě');
  expect(shownOf(card)).toContain('Náhled faktury tahle verze aplikace neumí přečíst. Aktualizuj aplikaci.');
  expect(approveOf(card)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(approveOf(card)?.props.accessibilityHint).toBe('Náhled faktury tahle verze aplikace neumí přečíst. Aktualizuj aplikaci.');
});

it('celý náhled ukáže v kartě viditelné tlačítko i podržení položky: údaje odběratele, účet a součty, nic podruhé', async () => {
  const warning = 'Na faktuře bude chybět údaj o zápisu v rejstříku.';
  const card = await showCard(withPreview((preview) => ({ ...preview, warnings: [{ code: 'registry_entry_missing', reason: warning }], bank_account: { number: '123456789/0100', iban: 'CZ6501000000000123456789' } })));
  const preview = ['Odběratel', 'Dlouhá 12, 110 00 Praha', 'Bankovní účet', 'Účet', '123456789/0100', 'IBAN', 'CZ65 0100 0000 0001 2345 6789', 'Základ', '9 400 Kč', 'DPH celkem', 'Celkem'];
  expect(shownOf(card)).not.toContain('123456789/0100');
  const before = shownOf(card);

  await tap(buttonNamed(card, 'Celý náhled'));
  const open = shownOf(card);
  expect(open).toEqual(expect.arrayContaining(preview));
  for (const repeated of ['Jan Novák', 'Platba', 'Splatnost', 'Upozornění', warning]) {
    expect(open.filter((text) => text === repeated)).toHaveLength(before.filter((text) => text === repeated).length);
  }

  await tap(buttonNamed(card, 'Skrýt náhled'));
  expect(shownOf(card)).not.toContain('123456789/0100');

  const line = labelledOf(card).find((node) => String(node.props.accessibilityLabel).startsWith('Pokládka vinylu'));
  await act(async () => line?.props.onLongPress());
  expect(shownOf(card)).toEqual(expect.arrayContaining(preview));
});

it('odběratel jen se jménem, bez účtu a neplátce bez rozdílu k úhradě: v náhledu není nic navíc, tlačítko chybí', async () => {
  const card = await showCard(withPreview((preview) => ({ ...nonPayer(preview), buyer: { name: 'Karel Beneš' }, bank_account: null })));

  expect(buttonNamed(card, 'Celý náhled')).toBeUndefined();
  expect(shownOf(card)).not.toEqual(expect.arrayContaining(['Odběratel']));
  expect(shownOf(card)).not.toContain('Celkem');
});

it('neplátce s účtem: náhled je jen bankovní účet, bez řádku Celkem, a upozornění je jednou', async () => {
  const warning = 'Na faktuře bude chybět údaj o zápisu v rejstříku.';
  const card = await showCard(withPreview((preview) => ({ ...nonPayer(preview), buyer: { name: 'Karel Beneš' }, warnings: [{ code: 'registry_entry_missing', reason: warning }] })));
  await tap(buttonNamed(card, 'Celý náhled'));
  const shown = shownOf(card);

  expect(shown).toEqual(expect.arrayContaining(['Bankovní účet', 'Účet', 'IBAN']));
  expect(shown).not.toContain('Odběratel');
  expect(shown).not.toContain('Celkem');
  expect(shown.filter((text) => text === warning)).toHaveLength(1);
});
