import type { QueryClient } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { COMPANY, DAY_PATH, entry, open, page, requests, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { TestInstance } from 'test-renderer';
import { documentPdfTexts } from '@/documents/pdf/documentPdfTexts';
import type { ConversationDay } from './conversationSource';
import type { OpenProposal } from './proposals/proposalModule';
import { invoiceProposal } from './proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * PDF vystaveného dokladu z rozhovoru (#1508). Co karta opravdu vystavila, říká den (`decided_proposals`: `document_id`
 * jen u provedeného schválení vystavení). Po schválení s podpisem je „Otevřít PDF“ pod stopou, až den potvrdí provedení;
 * neprovedené (`failed`) ani odmítnuté nic nenabídne. Po restartu, po schválení větou nebo na druhém telefonu, kdy
 * rozhovor kartu nemá, stojí „Otevřít PDF“ na místě karty.
 */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const INVOICE = '0193a3c4-0000-7000-8000-000000000001';
const CREDIT_NOTE = '0193a3c4-0000-7000-8000-0000000000c1';
/** Druh a číslo dokladu, jak je server pošle ve stopě dne. */
const NAMES: Record<string, readonly [string, string]> = { [INVOICE]: ['Faktura', '2026000018'], [CREDIT_NOTE]: ['Dobropis', 'D2026000004'] };
const OPEN_INVOICE = `${documentPdfTexts.open}, Faktura 2026000018`;
const OPEN_CREDIT_NOTE = `${documentPdfTexts.open}, Dobropis D2026000004`;
const pdfPath = (document: string) => `/companies/${COMPANY}/documents/${document}/pdf`;
const invoice: OpenProposal = invoiceProposal();

type Decided = ConversationDay['decided_proposals'][number];
const decided = (proposalId: string, outcome: Decided['outcome'], documentId: string | null, answer: Decided['answer'] = { decision: 'approve' }): Decided => ({
  proposal_id: proposalId,
  answer,
  answered_via: 'card',
  outcome,
  document_id: documentId,
  document_kind: documentId === null ? null : (NAMES[documentId]?.[0] ?? null),
  document_number: documentId === null ? null : (NAMES[documentId]?.[1] ?? null),
});

/** Všechna tlačítka „Otevřít PDF“ v rozhovoru, ať nesou jakýkoli doklad. */
const pdfButtons = (screen: TestInstance) => byType(screen, 'Pressable').filter((node) => String(node.props.accessibilityLabel ?? '').startsWith(documentPdfTexts.open));

type Reply = { status: number; body?: unknown; text?: string; headers?: Record<string, string> };
const pdf: Reply = { status: 200, text: '%PDF-1.7', headers: { 'Content-Disposition': 'inline; filename=2026000007.pdf' } };
const signer = { supported: true, publicKey: async () => 'cHVibGlj', sign: async () => 'c2lnbmF0dXJl' };

/**
 * Rozhovor s kartou faktury (podpis vždy, jako ze serveru). Dokud neodpoví, den o ní nic neví; po odpovědi den nese
 * `after` (jak provedení dopadlo; `null`: dnešek kartu nenese, vyřízená před půlnocí).
 */
async function withInvoiceCard(after: Decided | null) {
  const world: { answered: boolean; after: Decided | null } = { answered: false, after };
  const opened = await open(
    (request: Recorded) => {
      if (request.method === 'POST') {
        world.answered = true;

        return { status: 200, body: { proposal_id: invoice.id, status: 'answered' } };
      }
      if (request.method === 'PUT' && request.path.startsWith('/devices/')) return { status: 200, body: { id: 'device-1' } };
      if (request.path.endsWith('/pdf')) return pdf;

      return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null, decided_proposals: world.answered && world.after !== null ? [world.after] : [] }) };
    },
    () => ({ status: 200, body: { proposals: world.answered ? [] : [invoice] } }),
  );
  opened.signing.current = signer;

  return { ...opened, executed: (next: Decided) => (world.after = next) };
}

const press = async (screen: TestInstance, label: string) => {
  await tap(byType(screen, 'Pressable').find((node) => node.props.accessibilityLabel === label) ?? buttonNamed(screen, label));
  await settle();
};

/**
 * Schválí kartu faktury s podpisem a počká na odpověď serveru a na čtení dne po ní. Podpis počítá otisk skutečným Web
 * Crypto, takže pod zátěží trvá déle než pevný počet kol `settle()`; čeká se proto na to, co se stalo.
 */
async function approveWithSignature({ screen, server }: Awaited<ReturnType<typeof withInvoiceCard>>) {
  await press(screen, 'Schválit');
  await press(screen, 'Potvrdit a schválit');
  await vi.waitFor(async () => {
    await settle();
    const posted = server.requests.findIndex(({ method }) => method === 'POST');
    expect(posted).toBeGreaterThanOrEqual(0);
    expect(requests({ requests: server.requests.slice(posted) }, 'GET', DAY_PATH)).not.toHaveLength(0);
  });
  // Odpověď se čtením dne ještě musí doběhnout do obrazovky.
  await settle();
}

/** Obnova výpisu karet (jako interval 30 s). */
const refreshList = async (client: QueryClient) => {
  await act(async () => client.invalidateQueries({ queryKey: ['proposals'] }));
  await settle();
};

it('schválení faktury s podpisem: PDF až po provedení, pod stopou, a otevře vystavenou fakturu', async () => {
  const opened = await withInvoiceCard(decided(invoice.id, 'approved', INVOICE));
  const { screen, server, pdfs } = opened;
  expect(pdfButtons(screen)).toHaveLength(0);

  await approveWithSignature(opened);
  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');
  expect(textsOf(screen)).toContain('Faktura 2026000018');

  await press(screen, OPEN_INVOICE);

  expect(requests(server, 'GET', pdfPath(INVOICE))).toHaveLength(1);
  expect(pdfs.shown.map(({ fileName }) => fileName)).toEqual(['2026000007.pdf']);
});

it('schválení, které server neprovedl (failed): stopa zůstane, PDF se nenabídne', async () => {
  const opened = await withInvoiceCard(decided(invoice.id, 'failed', null));
  const { screen } = opened;

  await approveWithSignature(opened);

  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');
  expect(pdfButtons(screen)).toHaveLength(0);
  expect(textsOf(screen).filter((text) => text.startsWith('Faktura'))).toHaveLength(0);
});

it('provedení ještě běží: PDF přibude, až den řekne, že doklad vznikl', async () => {
  const opened = await withInvoiceCard(decided(invoice.id, null, null));
  const { screen, client, executed } = opened;

  await approveWithSignature(opened);
  expect(pdfButtons(screen)).toHaveLength(0);

  // Exekutor fakturu vystavil; den se přečte znovu s další obnovou výpisu karet.
  executed(decided(invoice.id, 'approved', INVOICE));
  await refreshList(client);

  expect(buttonNamed(screen, OPEN_INVOICE)).toBeDefined();
});

it('karta vyřízená před půlnocí, kterou dnešek nenese: den se s obnovami výpisu dál nečte', async () => {
  const opened = await withInvoiceCard(null);
  const { server, client } = opened;

  await approveWithSignature(opened);
  const read = requests(server, 'GET', DAY_PATH).length;
  await refreshList(client);
  await refreshList(client);

  expect(requests(server, 'GET', DAY_PATH)).toHaveLength(read);
});

it('druhý telefon v živé relaci: kartu schválil jinde, PDF přibude po provedení bez restartu', async () => {
  const world: { list: OpenProposal[]; decided: Decided[] } = { list: [invoice], decided: [] };
  const { screen, server, client } = await open(
    (request) => {
      if (request.path.endsWith('/pdf')) return pdf;

      return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null, decided_proposals: world.decided }) };
    },
    () => ({ status: 200, body: { proposals: world.list } }),
  );
  // Na prvním telefonu schváleno, provedení ještě běží.
  world.list = [];
  world.decided = [decided(invoice.id, null, null)];
  await refreshList(client);
  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');
  expect(pdfButtons(screen)).toHaveLength(0);

  world.decided = [decided(invoice.id, 'approved', INVOICE)];
  await refreshList(client);
  await press(screen, OPEN_INVOICE);

  expect(requests(server, 'GET', pdfPath(INVOICE))).toHaveLength(1);
});

it('odmítnutí nic nevystaví a PDF nenabídne', async () => {
  const { screen } = await withInvoiceCard(decided(invoice.id, 'declined', null, { decision: 'decline' }));

  await press(screen, 'Ještě ne.');

  expect(textsOf(screen)).toContain('Tvoje odpověď: Ještě ne.');
  expect(pdfButtons(screen)).toHaveLength(0);
});

/** Rozhovor bez karty (restart, druhý telefon, schváleno větou): na místě karty je jen záznam a den nese `decisions`. */
async function withoutCard(decisions: Decided[]) {
  const place = { ...entry(2, 'assistant', null), proposal_id: 'p-credit-note' };

  return open((request) => {
    if (request.path.endsWith('/pdf')) return { status: 404, body: { message: 'Not found.' } };

    return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([entry(1, 'tradesman', 'Vystav Novákovi dobropis.'), place], { changes: null, decided_proposals: decisions }) };
  });
}

it('po restartu nebo na druhém telefonu je „Otevřít PDF“ na místě karty dobropisu a otevře dobropis', async () => {
  const { screen, server } = await withoutCard([{ ...decided('p-credit-note', 'approved', CREDIT_NOTE), answered_via: 'conversation' }]);

  await press(screen, OPEN_CREDIT_NOTE);

  expect(requests(server, 'GET', pdfPath(CREDIT_NOTE))).toHaveLength(1);
  expect(requests(server, 'GET', pdfPath(INVOICE))).toHaveLength(0);
  expect(textsOf(screen)).toContain(documentPdfTexts.preparing);
});

it('karta bez vystaveného dokladu (neprovedená, jiný příkaz) na svém místě nic nenechá', async () => {
  const { screen } = await withoutCard([decided('p-credit-note', 'failed', null)]);

  expect(pdfButtons(screen)).toHaveLength(0);
});

it('dvě vystavené karty pod sebou: každé „Otevřít PDF“ říká, o jaký doklad jde, oku i čtečce', async () => {
  const second = { ...entry(3, 'assistant', null), proposal_id: 'p-invoice' };
  const { screen, server } = await open((request) =>
    request.path.endsWith('/pdf')
      ? pdf
      : {
          status: 200,
          body: request.path.endsWith('/entries')
            ? { entries: [] }
            : page([entry(1, 'tradesman', 'Vystav obojí.'), { ...entry(2, 'assistant', null), proposal_id: 'p-credit-note' }, second], {
                changes: null,
                decided_proposals: [decided('p-credit-note', 'approved', CREDIT_NOTE), decided('p-invoice', 'approved', INVOICE)],
              }),
        },
  );

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Dobropis D2026000004', 'Faktura 2026000018']));
  expect(pdfButtons(screen).map((node) => node.props.accessibilityLabel)).toEqual([OPEN_CREDIT_NOTE, OPEN_INVOICE]);

  await press(screen, OPEN_INVOICE);

  expect(requests(server, 'GET', pdfPath(INVOICE))).toHaveLength(1);
  expect(requests(server, 'GET', pdfPath(CREDIT_NOTE))).toHaveLength(0);
});
