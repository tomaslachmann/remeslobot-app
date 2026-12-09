import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { documentPdfTexts } from './documentPdfTexts';
import { OpenDocumentPdf } from './OpenDocumentPdf';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

const COMPANY = '0192f0c1-7a3e-7000-8000-000000000001';
const DOCUMENT = '0192f0c1-7a3e-7000-8000-0000000000d1';
const PDF_PATH = `/companies/${COMPANY}/documents/${DOCUMENT}/pdf`;
const PDF = '%PDF-1.7 doklad';
const OPEN = documentPdfTexts.open;

beforeEach(() => resetNativeSystem());
afterEach(async () => unmountAll());

type Handler = Parameters<typeof fakeServices>[0];

async function openWith(handler: Handler) {
  const fake = fakeServices(handler);
  fake.server.setToken('device-token');
  provideServices(fake.services);
  const screen = await renderNative(<OpenDocumentPdf companyId={COMPANY} documentId={DOCUMENT} />);

  return { ...fake, screen };
}

const pdfReply = (headers: Record<string, string> = { 'Content-Disposition': 'inline; filename=2026000015.pdf' }) => ({ status: 200, text: PDF, headers });
const decoded = (bytes: Uint8Array | undefined) => new TextDecoder().decode(bytes);

it('hotové PDF stáhne autorizovaně a otevře ho v telefonu pod tištěným číslem dokladu', async () => {
  const { screen, server, pdfs } = await openWith(() => pdfReply());

  await tap(buttonNamed(screen, OPEN));

  expect(server.requests.map((request) => [request.method, request.path])).toEqual([['GET', PDF_PATH]]);
  expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer device-token');
  expect(pdfs.shown.map((pdf) => pdf.fileName)).toEqual(['2026000015.pdf']);
  expect(decoded(pdfs.shown[0]?.bytes)).toBe(PDF);
  expect(textsOf(screen)).toEqual([OPEN]);
});

it('bez jména v hlavičce dostane soubor ID dokladu; jméno, které není bezpečné pro soubor, se nepoužije', async () => {
  const { screen, pdfs } = await openWith(() => pdfReply({ 'Content-Disposition': 'inline; filename=../x.pdf' }));

  await tap(buttonNamed(screen, OPEN));

  expect(pdfs.shown.map((pdf) => pdf.fileName)).toEqual([`${DOCUMENT}.pdf`]);
});

it('PDF se ještě připravuje (404): věta bez chyby, nic se neotevře a čtečka ji přečte', async () => {
  const { screen, pdfs } = await openWith(() => ({ status: 404, body: { message: 'Not found.' } }));

  await tap(buttonNamed(screen, OPEN));

  expect(pdfs.shown).toEqual([]);
  expect(textsOf(screen)).toEqual([OPEN, documentPdfTexts.preparing]);
  expect(nativeSystem.announcements).toEqual([documentPdfTexts.preparing]);
});

it('bez sítě čitelná chyba; nic nečeká ve frontě a další ťuknutí stáhne PDF znovu', async () => {
  let online = false;
  const { screen, server, pdfs } = await openWith(() => (online ? pdfReply() : 'network'));

  await tap(buttonNamed(screen, OPEN));
  expect(textsOf(screen)).toEqual([OPEN, documentPdfTexts.offline]);
  expect(nativeSystem.announcements).toEqual([documentPdfTexts.offline]);
  expect(server.requests).toHaveLength(1);

  online = true;
  await tap(buttonNamed(screen, OPEN));

  expect(server.requests).toHaveLength(2);
  expect(pdfs.shown).toHaveLength(1);
  expect(textsOf(screen)).toEqual([OPEN]);
});

it('odmítnutí serveru ukáže jeho text', async () => {
  const { screen } = await openWith(() => ({ status: 422, body: { code: 'forbidden', message: 'Doklad patří jiné firmě.' } }));

  await tap(buttonNamed(screen, OPEN));

  expect(textsOf(screen)).toEqual([OPEN, 'Doklad patří jiné firmě.']);
});

it('když telefon PDF neotevře, řekne to a nepředstírá úspěch', async () => {
  const { screen, pdfs } = await openWith(() => pdfReply());
  pdfs.show = async () => Promise.reject(new Error('no viewer'));

  await tap(buttonNamed(screen, OPEN));

  expect(textsOf(screen)).toEqual([OPEN, documentPdfTexts.viewerFailed]);
});

it('chyba prohlížeče s `code` i `message` (nativní chyba Expo) neukáže svůj text, jen čitelnou větu', async () => {
  const { screen, pdfs } = await openWith(() => pdfReply());
  pdfs.show = async () => Promise.reject(Object.assign(new Error('ERR_UNAVAILABLE: Sharing is not available'), { code: 'ERR_UNAVAILABLE' }));

  await tap(buttonNamed(screen, OPEN));

  expect(textsOf(screen)).toEqual([OPEN, documentPdfTexts.viewerFailed]);
});

it('403 ze serveru ukáže text serveru a nic se neotevře', async () => {
  const { screen, pdfs } = await openWith(() => ({ status: 403, body: { code: 'forbidden', message: 'Tenhle doklad nesmíš otevřít.' } }));

  await tap(buttonNamed(screen, OPEN));

  expect(pdfs.shown).toEqual([]);
  expect(textsOf(screen)).toEqual([OPEN, 'Tenhle doklad nesmíš otevřít.']);
});

it('během stahování tlačítko pracuje, čtečka ho slyší jako nedostupné a další ťuknutí nic nepošle', async () => {
  let release: (reply: ReturnType<typeof pdfReply>) => void = () => undefined;
  const { screen, server, pdfs } = await openWith((_request: Recorded) => new Promise((resolve) => (release = resolve)));

  await tap(buttonNamed(screen, OPEN));
  const button = buttonNamed(screen, OPEN);
  expect(button?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  expect(button?.props.accessibilityHint).toBe(documentPdfTexts.openHint);
  await tap(button);
  expect(server.requests).toHaveLength(1);

  release(pdfReply());
  await vi.waitFor(() => expect(pdfs.shown).toHaveLength(1));
  await vi.waitFor(() => expect(buttonNamed(screen, OPEN)?.props.accessibilityState).toMatchObject({ busy: false }));
});
