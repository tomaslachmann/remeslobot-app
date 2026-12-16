import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, rerenderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { ProposalCard, type ProposalState } from '@/conversation/proposals/conversationProposals';
import type { CardLine } from '@/conversation/proposals/lines/cardLines';
import type { OpenProposal, ProposalAnswer, ProposalOf } from '@/conversation/proposals/proposalModule';
import { invoiceProposal } from '@/conversation/proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

/* Přepsání ceny, množství a sazby přímo na kartě faktury (#1510): ťuknutí, přepis a odeslání s verzí konceptu. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const idle: ProposalState = { busy: null, failure: null, outcome: null };
type Revise = (proposal: OpenProposal, expectedVersion: number, lines: readonly CardLine[]) => Promise<boolean> | false;

const show = (revise: Revise | undefined, proposal: OpenProposal = invoiceProposal(), state: ProposalState = idle) =>
  renderNative(<ProposalCard proposal={proposal} state={state} arriving={false} onChoose={() => undefined} onReviseLines={revise} onOpenRoom={() => undefined} />);

const rowOf = (card: TestInstance, name: string) => byType(card, 'Pressable').find((node) => String(node.props.accessibilityLabel).startsWith(name));
const field = (card: TestInstance, label: string) => byType(card, 'TextInput').find((node) => node.props.accessibilityLabel === label);
const write = (card: TestInstance, label: string, text: string) => act(async () => field(card, label)?.props.onChangeText(text));

/** Vstup karty s jinými hodnotami náhledu; zbytek jako ze serveru. */
function withPreview(change: (preview: ProposalAnswer) => ProposalAnswer): ProposalOf<'approval'> {
  const proposal = invoiceProposal();
  const input = proposal.payload.command.input as ProposalAnswer;

  return { ...proposal, payload: { ...proposal.payload, command: { type: 'issue_invoice', input: { ...input, preview: change(input.preview as ProposalAnswer) } } } };
}

const vinyl: CardLine = { name: 'Pokládka vinylu', quantity: '24.000', unit: 'square_metre', unit_price: 35000, vat_code: 'reduced' };

it('ťuknutí na položku otevře pole s cenou a množstvím; ostatní položky zůstanou k čtení', async () => {
  const card = await show(async () => true);

  expect(field(card, 'Cena za jednotku v Kč')).toBeUndefined();
  await tap(rowOf(card, 'Pokládka vinylu'));

  expect(field(card, 'Cena za jednotku v Kč')?.props.value).toBe('350');
  expect(field(card, 'Množství')?.props.value).toBe('24');
  expect(byType(card, 'TextInput')).toHaveLength(2);
});

it('přepsaná cena odejde jako všechny položky v haléřích s verzí konceptu z karty, ostatní beze změny', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await write(card, 'Cena za jednotku v Kč', '1 250,5');
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise).toHaveBeenCalledTimes(1);
  expect(revise).toHaveBeenCalledWith(expect.objectContaining({ id: 'p-invoice' }), 3, [
    { ...vinyl, unit_price: 125050 },
    { name: 'Lišty', quantity: '12.500', unit: 'metre', unit_price: 4000, vat_code: 'reduced' },
    { name: 'Doprava', quantity: '1', unit: 'lump_sum', unit_price: 50000, vat_code: 'reduced' },
  ]);
  expect(field(card, 'Cena za jednotku v Kč')).toBeUndefined();
});

it('přepsané množství a sazba odejdou s ostatními hodnotami položky', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await write(card, 'Množství', '12,5');
  await tap(byType(card, 'Pressable').find((node) => node.props.accessibilityLabel === 'Základní'));
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise.mock.calls[0]?.[2][0]).toEqual({ ...vinyl, quantity: '12.5', vat_code: 'standard' });
});

it('neplatný zápis ceny ukáže důvod a uložit nejde; nic neodejde', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await write(card, 'Cena za jednotku v Kč', 'hodně');

  expect(textsOf(card)).toContain('Napiš cenu, třeba 350 nebo 350,50.');
  expect(buttonNamed(card, 'Uložit')?.props.accessibilityState).toMatchObject({ disabled: true });
  await tap(buttonNamed(card, 'Uložit'));
  expect(revise).not.toHaveBeenCalled();
});

it('beze změny se nic neposílá a pole se zavře', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise).not.toHaveBeenCalled();
  expect(field(card, 'Cena za jednotku v Kč')).toBeUndefined();
});

it('když server úpravu nevezme, pole zůstane otevřené s rozepsanou hodnotou', async () => {
  const card = await show(async () => false);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await write(card, 'Cena za jednotku v Kč', '400');
  await tap(buttonNamed(card, 'Uložit'));

  expect(field(card, 'Cena za jednotku v Kč')?.props.value).toBe('400');
});

it('Zrušit zavře pole a nic neodešle', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await tap(buttonNamed(card, 'Zrušit'));

  expect(field(card, 'Cena za jednotku v Kč')).toBeUndefined();
  expect(revise).not.toHaveBeenCalled();
});

it('při odesílání jsou položky i tlačítka neaktivní', async () => {
  const busy = await show(async () => true, invoiceProposal(), { ...idle, busy: 'Uložit' });

  expect(rowOf(busy, 'Pokládka vinylu')?.props.disabled).toBe(true);
});

it('když se odesílá, otevřené pole nejde dál měnit ani uložit nebo zrušit', async () => {
  const card = await show(async () => true);
  await tap(rowOf(card, 'Pokládka vinylu'));
  await write(card, 'Cena za jednotku v Kč', '400');

  await rerenderNative(<ProposalCard proposal={invoiceProposal()} state={{ ...idle, busy: 'Uložit' }} arriving={false} onChoose={() => undefined} onReviseLines={async () => true} onOpenRoom={() => undefined} />);

  expect(field(card, 'Cena za jednotku v Kč')?.props.editable).toBe(false);
  expect(buttonNamed(card, 'Uložit')?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(buttonNamed(card, 'Zrušit')?.props.accessibilityState).toMatchObject({ disabled: true });
});

it('ťuknutí na už vybranou sazbu je volba: pošle se se stejným kódem, i když se nic jiného nezměnilo', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  await tap(byType(card, 'Pressable').find((node) => node.props.accessibilityLabel === 'Snížená'));
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise.mock.calls[0]?.[2][0]).toEqual(vinyl);
});

it('nulové nebo nejednoznačné množství („1.500“) se nepošle a pole řekne proč', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(revise);

  await tap(rowOf(card, 'Pokládka vinylu'));
  for (const typed of ['0', '1.500']) {
    await write(card, 'Množství', typed);
    expect(textsOf(card)).toContain('Napiš množství, třeba 24 nebo 12,5.');
    expect(buttonNamed(card, 'Uložit')?.props.accessibilityState).toMatchObject({ disabled: true });
  }
  expect(revise).not.toHaveBeenCalled();
});

it('pole má viditelné popisky cen, množství i sazby a čtečka se přesune na název položky', async () => {
  const card = await show(async () => true);

  await tap(rowOf(card, 'Pokládka vinylu'));

  expect(textsOf(card)).toEqual(expect.arrayContaining(['Cena za jednotku v Kč', 'Množství', 'Sazba DPH']));
  expect(nativeSystem.accessibilityEvents.some(({ type }) => type === 'focus')).toBe(true);
});

it('neplátce DPH sazbu nemění: pole nemá volbu sazby a posílá `null`', async () => {
  const revise = vi.fn<Revise>(async () => true);
  const card = await show(
    revise,
    withPreview((preview) => ({ ...preview, lines: (preview.lines as ProposalAnswer[]).map((line) => ({ ...line, vat_code: null, vat_rate_bp: 0 })) })),
  );

  await tap(rowOf(card, 'Pokládka vinylu'));
  expect(byType(card, 'Pressable').some((node) => node.props.accessibilityLabel === 'Základní')).toBe(false);
  await write(card, 'Cena za jednotku v Kč', '360');
  await tap(buttonNamed(card, 'Uložit'));

  expect(revise.mock.calls[0]?.[2][0]).toEqual({ ...vinyl, unit_price: 36000, vat_code: null });
});

it('řádek říká, že jde přepsat, a bez úpravy z rozhovoru ani s nečitelnou verzí je jen k čtení', async () => {
  const editable = await show(async () => true);
  const readOnly = await show(undefined);
  const withoutVersion = invoiceProposal();
  const { expected_version: _version, ...input } = withoutVersion.payload.command.input as ProposalAnswer;
  const noVersion = await show(async () => true, { ...withoutVersion, payload: { ...withoutVersion.payload, command: { type: 'issue_invoice', input } } });

  expect(rowOf(editable, 'Pokládka vinylu')?.props.accessibilityHint).toBe('Ťuknutím přepíšeš cenu, množství nebo sazbu.');
  expect(rowOf(readOnly, 'Pokládka vinylu')?.props.accessibilityRole).toBeUndefined();
  expect(rowOf(noVersion, 'Pokládka vinylu')?.props.accessibilityRole).toBeUndefined();
});
