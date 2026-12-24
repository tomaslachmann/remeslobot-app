import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { documentPdfTexts } from '@/documents/pdf/documentPdfTexts';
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

/** Rozhovor s kartou dokumentu; čtení PDF odpoví `status`. */
async function showing(status: number) {
  const entries = [entry(1, 'assistant', 'Dokument je uložený.', 'turn-1'), { ...entry(2, 'assistant', null, 'turn-1'), block: paper }];
  const paths: string[] = [];
  const opened = await open((request) => {
    if (!request.path.endsWith('/pdf')) return { status: 200, body: page(entries, { changes: null }) };
    paths.push(request.path);

    return { status, body: { code: 'not_found', message: 'Záznam nebyl nalezen.' } };
  });
  await settle();

  return { ...opened, paths };
}

it('karta dokumentu má název a ťuknutím si vyžádá PDF toho dokumentu', async () => {
  const { screen, paths } = await showing(404);

  expect(textsOf(screen)).toContain('Záruční list');
  await tap(buttonNamed(screen, OPEN));
  await settle();

  expect(paths).toHaveLength(1);
  expect(paths[0]).toContain(`/papers/${PAPER}/pdf`);
  expect(textsOf(screen)).toContain(documentPdfTexts.preparing);
});
