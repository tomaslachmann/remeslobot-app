import type { TestInstance } from 'test-renderer';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { invoiceProposal } from '@/conversation/proposals/stories/proposalSamples';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Úprava položek na kartě faktury (#1510) přes celý rozhovor: zápis s verzí a klíčem, nová karta, konflikt. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const LINES = `${PROPOSALS_PATH}/p-invoice/lines`;
const REVISED = { version: 4, proposal_id: 'p-invoice-2', blockers: [] };

/** Nová karta po úpravě: táž faktura s jinou cenou a verzí konceptu. */
const revisedCard = () => {
  const card = invoiceProposal();
  const input = card.payload.command.input as Record<string, unknown>;

  return { ...card, id: 'p-invoice-2', payload: { ...card.payload, command: { ...card.payload.command, input: { ...input, expected_version: 4, payable: 1502800 } } } };
};

async function conversation(write: () => { status: number; body?: unknown }, listed: () => unknown[] = () => [invoiceProposal()]) {
  return open(
    (request) => (request.method === 'PUT' ? write() : { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: listed() } }),
  );
}

const rewritePrice = async (screen: TestInstance, price: string) => {
  const row = byType(screen, 'Pressable').find((node) => String(node.props.accessibilityLabel).startsWith('Pokládka vinylu'));
  await tap(row);
  await act(async () => byType(screen, 'TextInput').find((node) => node.props.accessibilityLabel === 'Cena za jednotku v Kč')?.props.onChangeText(price));
  await tap(buttonNamed(screen, 'Uložit'));
  await settle();
};

it('přepsaná cena odejde jako PUT s verzí z karty a klíčem; stará karta se složí a nová přijde z výpisu', async () => {
  let current = [invoiceProposal()] as unknown[];
  const { screen, server } = await conversation(
    () => {
      current = [revisedCard()];

      return { status: 200, body: REVISED };
    },
    () => current,
  );

  await rewritePrice(screen, '400');

  const [sent] = requests(server, 'PUT', LINES);
  expect(sent?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(sent?.body).toMatchObject({ expected_version: 3, lines: [{ name: 'Pokládka vinylu', unit_price: 40000, vat_code: 'reduced' }, { name: 'Lišty' }, { name: 'Doprava' }] });
  expect((sent?.body as { lines: unknown[] }).lines).toHaveLength(3);
  expect(textsOf(screen)).toContain('Položky upravené, karta nahrazená novou.');
  expect(textsOf(screen).some((text) => text.includes('15\u00A0028'))).toBe(true);
});

it('konflikt (položky mezitím změnila Bára) složí starou kartu s vysvětlením a načte aktuální', async () => {
  let current = [invoiceProposal()] as unknown[];
  const { screen, server } = await conversation(
    () => {
      current = [{ ...revisedCard(), supersedes_id: 'p-invoice' }];

      return { status: 409, body: { code: 'conflict', message: 'Koncept se mezitím změnil.' } };
    },
    () => current,
  );
  const before = requests(server, 'GET', PROPOSALS_PATH).length;

  await rewritePrice(screen, '400');

  expect(textsOf(screen)).toContain('Položky se mezitím změnily. Ukazuju aktuální kartu.');
  expect(textsOf(screen)).not.toContain('Staženo, nahrazeno novější otázkou.');
  expect(requests(server, 'GET', PROPOSALS_PATH).length).toBeGreaterThan(before);
  expect(textsOf(screen).some((text) => text.includes('15\u00A0028'))).toBe(true);
});

it('karta vyřízená jinde (already_decided) se složí do stopy a pole nezůstane otevřené', async () => {
  let current = [invoiceProposal()] as unknown[];
  const { screen } = await conversation(
    () => {
      current = [];

      return { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };
    },
    () => current,
  );

  await rewritePrice(screen, '400');

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(byType(screen, 'TextInput').some((node) => node.props.accessibilityLabel === 'Cena za jednotku v Kč')).toBe(false);
});

it('odmítnutí (sazba, kterou firma nesmí použít) ukáže větu ze serveru a pole zůstane otevřené', async () => {
  const { screen } = await conversation(() => ({ status: 422, body: { code: 'vat_code_not_applicable', message: 'Tuhle sazbu firma použít nesmí.' } }));

  await rewritePrice(screen, '400');

  expect(textsOf(screen)).toContain('Tuhle sazbu firma použít nesmí.');
  expect(byType(screen, 'TextInput').find((node) => node.props.accessibilityLabel === 'Cena za jednotku v Kč')?.props.value).toBe('400');
});

it('vystavená faktura: odmítnutí řekne důvod a karta zůstane', async () => {
  const { screen } = await conversation(() => ({ status: 422, body: { code: 'document_already_issued', message: 'Doklad už je vystavený.' } }));

  await rewritePrice(screen, '400');

  expect(textsOf(screen)).toContain('Doklad už je vystavený.');
});

it('koncept po úpravě vystavit nejde: nová karta nevznikne a karta řekne proč', async () => {
  let current = [invoiceProposal()] as unknown[];
  const { screen } = await conversation(
    () => {
      current = [];

      return { status: 200, body: { version: 4, proposal_id: null, blockers: [{ code: 'bank_account_missing', reason: 'Chybí bankovní účet firmy.' }] } };
    },
    () => current,
  );

  await rewritePrice(screen, '400');

  expect(textsOf(screen)).toContain('Položky upravené. Fakturu zatím nejde vystavit: Chybí bankovní účet firmy.');
});
