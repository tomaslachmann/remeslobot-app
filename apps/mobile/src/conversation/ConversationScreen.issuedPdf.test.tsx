import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { COMPANY, open, page, requests, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { documentPdfTexts } from '@/documents/pdf/documentPdfTexts';
import { faceOf } from './proposals/conversationProposals';
import type { OpenProposal, ProposalApproval } from './proposals/proposalModule';
import { invoiceProposal } from './proposals/stories/proposalSamples';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/*
 * PDF vystaveného dokladu z karty v rozhovoru (#1508): po schválení karty, která doklad vystaví (faktura, dobropis),
 * je pod stopou „Otevřít PDF“ toho dokladu. Odmítnutí nic nevystaví a PDF nenabídne; karta bez dokladu taky ne.
 */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const OPEN = documentPdfTexts.open;
const INVOICE = '0193a3c4-0000-7000-8000-000000000001';
const CREDIT_NOTE = '0193a3c4-0000-7000-8000-0000000000c1';
const pdfPath = (document: string) => `/companies/${COMPANY}/documents/${document}/pdf`;

/** Karta faktury bez podpisu zařízení, ať jde schválit jedním ťuknutím; podpis se tu nezkouší. */
const invoice: OpenProposal = { ...invoiceProposal(), requires_signature: false };

const creditNote: OpenProposal = {
  ...invoice,
  id: 'p-credit-note',
  payload: { text: 'Vystavit dobropis na 2 000 Kč (Jan Novák)?', command: { type: 'issue_credit_note', input: { document_id: CREDIT_NOTE, expected_version: 1 } } },
};

const reply: OpenProposal = {
  ...invoice,
  id: 'p-reply',
  payload: { text: 'Poslat Novákovi odpověď?', command: { type: 'customer_reply', input: { reply: { text: 'Dobrý den, přijedu ve středu.', claims: [] } } } },
};

type Answer = { status: number; body?: unknown; text?: string; headers?: Record<string, string> };

async function conversation(card: OpenProposal, pdf: (request: Recorded) => Answer = () => ({ status: 404, body: { message: 'Not found.' } })) {
  return open(
    (request) => {
      if (request.method === 'POST') return { status: 200, body: {} };
      if (request.path.endsWith('/pdf')) return pdf(request);

      return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: [card] } }),
  );
}

it('karta faktury před schválením PDF nenabízí; po schválení je pod stopou a otevře PDF vystavené faktury', async () => {
  const { screen, server, pdfs } = await conversation(invoice, () => ({ status: 200, text: '%PDF-1.7', headers: { 'Content-Disposition': 'inline; filename=2026000007.pdf' } }));
  expect(buttonNamed(screen, OPEN)).toBeUndefined();

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();
  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');

  await tap(buttonNamed(screen, OPEN));
  await settle();

  expect(requests(server, 'GET', pdfPath(INVOICE))).toHaveLength(1);
  expect(pdfs.shown.map(({ fileName }) => fileName)).toEqual(['2026000007.pdf']);
});

it('PDF se po vystavení ještě připravuje (404): pod stopou věta bez chyby', async () => {
  const { screen } = await conversation(invoice);

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();
  await tap(buttonNamed(screen, OPEN));
  await settle();

  expect(textsOf(screen)).toContain(documentPdfTexts.preparing);
});

it('dobropis: po schválení otevře PDF dobropisu, ne faktury, ke které patří', async () => {
  const { screen, server } = await conversation(creditNote);

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();
  await tap(buttonNamed(screen, OPEN));
  await settle();

  expect(requests(server, 'GET', '/companies/').filter(({ path }) => path.endsWith('/pdf')).map(({ path }) => path)).toEqual([pdfPath(CREDIT_NOTE)]);
});

it('odmítnutí karty faktury nic nevystaví a PDF nenabídne', async () => {
  const { screen } = await conversation(invoice);

  await tap(buttonNamed(screen, 'Ještě ne.'));
  await settle();

  expect(textsOf(screen)).toContain('Tvoje odpověď: Ještě ne.');
  expect(buttonNamed(screen, OPEN)).toBeUndefined();
});

it('schválení karty, která doklad nevystavuje, PDF nenabídne', async () => {
  const { screen } = await conversation(reply);

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();

  expect(textsOf(screen)).toContain('Tvoje odpověď: Schválit');
  expect(buttonNamed(screen, OPEN)).toBeUndefined();
});

it('neúspěšné schválení (odmítnutí serveru) PDF nenabídne', async () => {
  const { screen } = await open(
    (request) => (request.method === 'POST' ? { status: 422, body: { code: 'document_incomplete', message: 'Fakturu teď vystavit nejde.' } } : { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: [invoice] } }),
  );

  await tap(buttonNamed(screen, 'Schválit'));
  await settle();

  expect(textsOf(screen)).toContain('Fakturu teď vystavit nejde.');
  expect(buttonNamed(screen, OPEN)).toBeUndefined();
});

it('schválení s podpisem zařízení nese doklad stejně: list podpisu vybere tutéž volbu', () => {
  const approval = faceOf(invoiceProposal())?.approval as ProposalApproval | undefined;

  expect(approval).toMatchObject({ signed: true, document: INVOICE });
});
