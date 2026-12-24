import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { documentPdfTexts, paperWordTexts } from '@/documents/pdf/documentPdfTexts';
import { entry, open, page, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const PAPER = '0192f0c1-7a3e-7000-8000-000000000022';
const paper: ConversationBlock = { type: 'paper', slots: { paper_id: PAPER, title: 'Záruční list' } };
const OPEN = `${documentPdfTexts.open}, Záruční list`;
const WORD = `${paperWordTexts.open}, Záruční list`;
const WORD_PATH = `/papers/${PAPER}/files/docx`;

type Reply = { status: number; body?: unknown; text?: string; headers?: Record<string, string> } | 'network';
const MISSING: Reply = { status: 404, body: { code: 'not_found', message: 'Záznam nebyl nalezen.' } };

/** Rozhovor s kartou dokumentu; na soubory dokumentu odpoví `reply` podle metody. */
async function showing(reply: (method: string) => Reply) {
  const entries = [entry(1, 'assistant', 'Dokument je uložený.', 'turn-1'), { ...entry(2, 'assistant', null, 'turn-1'), block: paper }];
  const calls: [string, string][] = [];
  const opened = await open((request) => {
    if (!request.path.includes('/papers/')) return { status: 200, body: page(entries, { changes: null }) };
    calls.push([request.method, request.path.slice(request.path.indexOf('/papers/'))]);

    return reply(request.method);
  });
  await settle();

  return { ...opened, calls };
}

it('karta dokumentu má název a ťuknutím si vyžádá PDF toho dokumentu', async () => {
  const { screen, calls } = await showing(() => MISSING);

  expect(textsOf(screen)).toContain('Záruční list');
  await tap(buttonNamed(screen, OPEN));
  await settle();

  expect(calls).toEqual([['GET', `/papers/${PAPER}/pdf`]]);
  expect(textsOf(screen)).toContain(documentPdfTexts.preparing);
});

it('Word, který ještě není, si první ťuknutí vyžádá a řekne, že se připravuje; hotový se stáhne a otevře', async () => {
  let ready = false;
  const { screen, calls, pdfs } = await showing((method) => {
    if (method === 'PUT') return { status: 204 };

    return ready ? { status: 200, text: 'PK word', headers: { 'Content-Disposition': `inline; filename=dokument-${PAPER}.docx` } } : MISSING;
  });

  await tap(buttonNamed(screen, WORD));
  await settle();

  expect(calls).toEqual([['GET', WORD_PATH], ['PUT', WORD_PATH]]);
  expect(textsOf(screen)).toContain(paperWordTexts.preparing);
  expect(textsOf(screen)).not.toContain(documentPdfTexts.preparing);
  expect(pdfs.shown).toEqual([]);

  ready = true;
  await tap(buttonNamed(screen, WORD));
  await settle();

  expect(calls).toHaveLength(3);
  expect(pdfs.shown.map((file) => file.fileName)).toEqual([`dokument-${PAPER}.docx`]);
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);
});

it('Word, který se nepodařilo vytvořit, ukáže větu serveru a sám se znovu nevyžádá', async () => {
  const { screen, calls } = await showing(() => ({ status: 422, body: { code: 'paper_docx_failed', message: 'Word dokumentu se nepodařilo vytvořit.' } }));

  await tap(buttonNamed(screen, WORD));
  await settle();

  expect(calls).toEqual([['GET', WORD_PATH]]);
  expect(textsOf(screen)).toContain('Word dokumentu se nepodařilo vytvořit.');
});

it('když vyžádání Wordu nedojde, netvrdí, že se připravuje', async () => {
  const { screen } = await showing((method) => (method === 'PUT' ? 'network' : MISSING));

  await tap(buttonNamed(screen, WORD));
  await settle();

  expect(textsOf(screen)).toContain(paperWordTexts.offline);
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);
});
