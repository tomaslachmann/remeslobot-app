import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { documentPdfTexts, paperWordTexts, paperWordWaiting } from '@/documents/pdf/documentPdfTexts';
import { entry, open, page, settle } from '@/testSupport/conversationScreen';
import { advance, until } from '@/testSupport/fakeClock';
import { nativeSystem, resetNativeSystem, setScreenFocused } from '@/testSupport/nativeMock';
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
  vi.useRealTimers();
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
async function showing(reply: (method: string, path: string) => Reply | Promise<Reply>) {
  const entries = [entry(1, 'assistant', 'Dokument je uložený.', 'turn-1'), { ...entry(2, 'assistant', null, 'turn-1'), block: paper }];
  const calls: [string, string][] = [];
  const opened = await open((request) => {
    if (!request.path.includes('/papers/')) return { status: 200, body: page(entries, { changes: null }) };
    calls.push([request.method, request.path.slice(request.path.indexOf('/papers/'))]);

    return reply(request.method, request.path);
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

const WORD_FILE: Reply = { status: 200, text: 'PK word', headers: { 'Content-Disposition': `inline; filename=dokument-${PAPER}.docx` } };
const WAITING = `${paperWordWaiting}, Záruční list`;
const reads = (calls: [string, string][]) => calls.filter(([method, path]) => method === 'GET' && path === WORD_PATH).length;
const busyOf = (button: ReturnType<typeof buttonNamed>) => button?.props.accessibilityState.busy;
/** Falešný je i čas, podle kterého se počítá termín čekání. */
const fakeClock = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
/** Krok, po kterém `until` posouvá čas, když čeká na další dotaz. */
const STEP = 500;

/** Karta, na jejíž Word se po ťuknutí čeká; `state.word` je, co zrovna odpoví čtení Wordu. Čas běží jen na pokyn testu. */
async function waitingForWord() {
  const state: { word: Reply } = { word: MISSING };
  const shown = await showing((method, path) => {
    if (path.endsWith('/pdf')) return { status: 200, text: '%PDF', headers: { 'Content-Disposition': 'inline; filename=list.pdf' } };

    return method === 'PUT' ? { status: 204 } : state.word;
  });
  fakeClock();
  await tap(buttonNamed(shown.screen, WORD));
  await until(() => expect(shown.calls).toEqual([['GET', WORD_PATH], ['PUT', WORD_PATH]]));
  await until(() => expect(buttonNamed(shown.screen, WAITING)).toBeDefined());

  return { ...shown, state };
}

it('jedno ťuknutí: Word si vyžádá jednou, počká na něj a sám ho otevře', async () => {
  const { screen, calls, pdfs, state } = await waitingForWord();

  await until(() => expect(reads(calls)).toBeGreaterThanOrEqual(3), STEP);
  expect(pdfs.shown).toEqual([]);

  state.word = WORD_FILE;
  await until(() => expect(busyOf(buttonNamed(screen, WORD))).toBe(false), STEP);

  expect(pdfs.shown.map((file) => file.fileName)).toEqual([`dokument-${PAPER}.docx`]);
  expect(calls.filter(([method]) => method === 'PUT')).toHaveLength(1);
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);
});

it('během čekání tlačítko pracuje, čtečka slyší, že se Word připravuje, a další ťuknutí nic nepošle', async () => {
  const { screen, calls } = await waitingForWord();
  const button = buttonNamed(screen, WAITING);

  expect(button?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  expect(nativeSystem.announcements).toContain(paperWordWaiting);
  await tap(button);

  expect(calls).toHaveLength(2);
});

it('když Word do 20 s nevznikne, řekne to, přestane se ptát a další ťuknutí zkusí znovu', async () => {
  const { screen, calls, pdfs, state } = await waitingForWord();
  const tappedAt = Date.now();

  await until(() => expect(textsOf(screen)).toContain(paperWordTexts.preparing), STEP);
  expect(Date.now() - tappedAt).toBeGreaterThanOrEqual(19_000);
  expect(nativeSystem.announcements).toContain(paperWordTexts.preparing);
  const asked = reads(calls);
  expect(asked).toBeLessThanOrEqual(11);
  await advance(20_000);
  expect(reads(calls)).toBe(asked);
  expect(pdfs.shown).toEqual([]);

  state.word = WORD_FILE;
  await tap(buttonNamed(screen, WORD));
  await until(() => expect(pdfs.shown).toHaveLength(1));
});

it('po návratu z jiné aplikace se po 20 s od ťuknutí už neptá ani neotevře', async () => {
  const { screen, calls, pdfs, state } = await waitingForWord();

  // V pozadí časovače stojí, hodiny jdou dál.
  vi.setSystemTime(Date.now() + 60_000);
  state.word = WORD_FILE;
  await until(() => expect(textsOf(screen)).toContain(paperWordTexts.preparing), STEP);

  expect(reads(calls)).toBe(1);
  expect(pdfs.shown).toEqual([]);
});

it('po návratu z jiné aplikace před termínem čekání doběhne', async () => {
  const { pdfs, state } = await waitingForWord();

  vi.setSystemTime(Date.now() + 10_000);
  state.word = WORD_FILE;

  await until(() => expect(pdfs.shown).toHaveLength(1), STEP);
});

it('platí poslední ťuknutí: „Otevřít PDF“ během čekání ho zruší a pozdější Word se neotevře', async () => {
  const { screen, calls, pdfs, state } = await waitingForWord();

  await tap(buttonNamed(screen, OPEN));
  await until(() => expect(pdfs.shown).toHaveLength(1));
  await until(() => expect(busyOf(buttonNamed(screen, WORD))).toBe(false));
  state.word = WORD_FILE;
  await advance(20_000);

  expect(pdfs.shown.map((file) => file.fileName)).toEqual(['list.pdf']);
  expect(reads(calls)).toBe(1);
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);
  expect(textsOf(screen)).not.toContain(paperWordTexts.viewerFailed);
});

it('když se příprava během čekání nepovede, ukáže větu serveru a dál se neptá', async () => {
  const { screen, calls, state } = await waitingForWord();

  state.word = { status: 422, body: { code: 'paper_docx_failed', message: 'Word dokumentu se nepodařilo vytvořit.' } };
  await until(() => expect(textsOf(screen)).toContain('Word dokumentu se nepodařilo vytvořit.'), STEP);
  await advance(20_000);

  expect(reads(calls)).toBe(2);
});

it.each([
  ['jiná obrazovka překryje rozhovor', async () => act(async () => setScreenFocused(false))],
  ['obrazovka se zavře', unmountAll],
])('%s: čekání se zruší, nic se dál nečte ani neotevře', async (_name, leave) => {
  const { calls, pdfs, state } = await waitingForWord();

  await leave();
  state.word = WORD_FILE;
  await advance(20_000);

  expect(reads(calls)).toBe(1);
  expect(pdfs.shown).toEqual([]);
});

it.each([
  ['hotový', WORD_FILE],
  ['ještě nevzniklý', MISSING],
])('odchod během prvního čtení: %s Word se neotevře, nečeká se na něj a tlačítko po návratu hned bere', async (_name, first) => {
  let release: (reply: Reply) => void = () => undefined;
  const { screen, calls, pdfs } = await showing((method) => (method === 'PUT' ? { status: 204 } : new Promise<Reply>((resolve) => (release = resolve))));
  fakeClock();
  await tap(buttonNamed(screen, WORD));
  await until(() => expect(reads(calls)).toBe(1));

  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  const left = Date.now();
  release(first);
  await until(() => expect(busyOf(buttonNamed(screen, WORD))).toBe(false));

  // Bez dvousekundového časovače na zrušeném čekání.
  expect(Date.now() - left).toBeLessThan(2000);
  expect(pdfs.shown).toEqual([]);
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);
});

it('po návratu na obrazovku po zrušeném čekání jde Word stáhnout dalším ťuknutím', async () => {
  const { screen, pdfs, state } = await waitingForWord();

  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  await until(() => expect(busyOf(buttonNamed(screen, WORD))).toBe(false));
  expect(textsOf(screen)).not.toContain(paperWordTexts.preparing);

  state.word = WORD_FILE;
  await tap(buttonNamed(screen, WORD));
  await until(() => expect(pdfs.shown).toHaveLength(1));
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
