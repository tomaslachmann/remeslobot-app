import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ConversationScreen } from '@/conversation/ConversationScreen';
import type { ConversationDay } from '@/conversation/conversationSource';
import type { Playback } from '@/conversation/speech/speechPlayer';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, entry, page, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem, setAppState, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const VOICE = 'https://hlas.test';
const question = { ...entry(1, 'assistant', 'Mám ji poslat?'), read_aloud: true, quick_replies: ['Pošli ji.', 'Ještě ne.'] };
const away: ConversationDay['absence'] = { id: 'absence-1', first_day: '2026-11-04', return_date: '2026-11-07' };

/** Rozhovor s odpovědí, kterou jde přečíst, a s přehrávačem, který si pamatuje, co hraje. */
async function open({ url = VOICE as string | null, entries = [question], absence = null as ConversationDay['absence'] } = {}) {
  const fake = fakeServices((request) => {
    if (request.path.endsWith('/proposals')) return { status: 200, body: { proposals: [] } };
    if (request.path.endsWith('/conversation/entries')) return { status: 200, body: { entries: [] } };
    if (request.method === 'PUT' && request.path.includes('/messages/')) return { status: 200, body: entry(2, 'tradesman', 'zpráva') };

    return { status: 200, body: page(entries, { absence }) };
  });
  const audio = { started: [] as { uri: string; headers: { Authorization: string } }[], stopped: 0, report: (_state: Playback) => undefined as void };
  fake.services.speech = {
    url,
    prepare: async () => (source, status) => {
      audio.started.push(source);
      audio.report = status;

      return () => void audio.stopped++;
    },
  };
  provideServices(fake.services);
  await fake.services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <ConversationScreen userId="user-1" companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, audio };
}

const buttons = (screen: TestInstance) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button');
const labels = (screen: TestInstance) => buttons(screen).map((node) => node.props.accessibilityLabel);

async function reading(options?: Parameters<typeof open>[0]) {
  const opened = await open(options);
  await tap(buttonNamed(opened.screen, 'Přečíst nahlas'));
  await settle();
  await act(async () => opened.audio.report('playing'));
  expect(labels(opened.screen)).toContain('Zastavit čtení');

  return opened;
}

it('„Přečíst nahlas“ pustí právě tu odpověď a „Zastavit čtení“ ji umlčí', async () => {
  const { screen, audio } = await reading();

  expect(audio.started).toEqual([{ uri: `${VOICE}/companies/${COMPANY}/speech/entry-1.wav`, headers: { Authorization: 'Bearer t-1' } }]);
  await tap(buttonNamed(screen, 'Zastavit čtení'));

  expect(audio.stopped).toBe(1);
  expect(labels(screen)).not.toContain('Zastavit čtení');
  expect(labels(screen)).toContain('Přečíst nahlas');
});

it.each<[string, (screen: TestInstance) => Promise<unknown>]>([
  ['psaní', (screen) => act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Po'))],
  ['odeslání z lišty', (screen) => typeAndSend(screen, 'Počkej.')],
  ['rychlá odpověď', (screen) => tap(buttonNamed(screen, 'Pošli ji.'))],
  ['mikrofon', (screen) => tap(buttonNamed(screen, 'Mluvit'))],
  ['odchod do jiné obrazovky', () => act(async () => setScreenFocused(false))],
  ['aplikace na pozadí', () => act(async () => setAppState('background'))],
])('čtení zastaví %s', async (_what, interrupt) => {
  const { screen, audio } = await reading();

  await interrupt(screen);
  await settle();

  expect(audio.stopped).toBe(1);
  expect(labels(screen)).not.toContain('Zastavit čtení');
});

it('čtení zastaví i „Ukončit“ u nepřítomnosti', async () => {
  const { screen, audio } = await reading({ absence: away });

  await tap(buttonNamed(screen, 'Ukončit nepřítomnost'));
  await settle();

  expect(audio.stopped).toBe(1);
});

it('selhání řekne větou i čtečce a jde zavřít; další pokus začne znovu', async () => {
  const { screen, audio } = await reading();

  await act(async () => audio.report('failed'));

  expect(textsOf(screen)).toContain('Hlas teď nejde přehrát.');
  expect(nativeSystem.announcements).toContain('Hlas teď nejde přehrát.');
  await tap(buttonNamed(screen, 'Zavřít'));
  expect(textsOf(screen)).not.toContain('Hlas teď nejde přehrát.');
  await tap(buttonNamed(screen, 'Přečíst nahlas'));
  await settle();
  expect(audio.started).toHaveLength(2);
});

it('bez služby hlasu, nebo když odpověď číst nejde, tlačítko není', async () => {
  const { screen: withoutVoice } = await open({ url: null });
  expect(labels(withoutVoice)).not.toContain('Přečíst nahlas');
  await unmountAll();

  const { read_aloud: _omitted, ...silent } = question;
  const { screen } = await open({ entries: [silent] as typeof question[] });
  expect(labels(screen)).toContain('Pošli ji.');
  expect(labels(screen)).not.toContain('Přečíst nahlas');
});
