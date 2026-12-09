import { act } from 'react';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationEntry } from '@/conversation/conversationSource';
import { entry, MESSAGES_PATH, open, page, PROPOSALS_PATH, requests, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { AssistantRow } from './rows/assistant/AssistantRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
});

const QUESTION = 'Mám mu napsat dnes, nebo až zítra?';
const OPTIONS = ['Napiš mu dnes.', 'Až zítra.', 'Zavolám mu sám.'];
const withReplies = (seq: number, replies: string[]): ConversationEntry => ({ ...entry(seq, 'assistant', QUESTION), quick_replies: replies });

const quickButtons = (screen: Parameters<typeof touchableOf>[0], options = OPTIONS) => options.map((label) => buttonNamed(screen, label));

const conversation = (entries: ConversationEntry[], write: () => { status: number; body?: unknown } | Promise<{ status: number; body?: unknown }> = () => ({ status: 200, body: entry(9, 'tradesman', OPTIONS[0] ?? '') })) =>
  open((call) => (call.method === 'PUT' ? write() : { status: 200, body: call.path.endsWith('/entries') ? { entries: [] } : page(entries, { changes: null }) }));

it('poslední zpráva Báry s možnostmi má pod sebou tlačítka s popiskem podle textu možnosti', async () => {
  const { screen } = await conversation([entry(1, 'tradesman', 'Co s Dvořákem?'), withReplies(2, OPTIONS)]);

  expect(textsOf(screen)).toContain(QUESTION);
  expect(quickButtons(screen).every((button) => button?.props.accessibilityRole === 'button')).toBe(true);
  expect(quickButtons(screen)).toHaveLength(3);
});

it('starší zpráva Báry možnosti nemá, i když je z mezipaměti nese', async () => {
  const { screen } = await conversation([withReplies(1, OPTIONS), entry(2, 'tradesman', 'Napiš mu dnes.'), entry(3, 'assistant', 'Hotovo.')]);

  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);
});

it('po další zprávě řemeslníka už možnosti nejsou', async () => {
  const { screen } = await conversation([withReplies(1, OPTIONS), entry(2, 'tradesman', 'Radši napíšu sám.')]);

  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);
});

it('zpráva Báry bez pole nemá žádná tlačítka', async () => {
  const { screen } = await conversation([entry(1, 'assistant', 'Dnes máš zaměření.')]);

  expect(textsOf(screen)).toContain('Dnes máš zaměření.');
  expect(touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button' && OPTIONS.includes(node.props.accessibilityLabel))).toEqual([]);
});

it('ťuknutí pošle právě jednu zprávu s textem možnosti a tlačítka zmizí', async () => {
  const { screen, server } = await conversation([withReplies(1, OPTIONS)]);

  await tap(buttonNamed(screen, OPTIONS[0] ?? ''));
  await settle();

  const sent = requests(server, 'PUT', MESSAGES_PATH);
  expect(sent).toHaveLength(1);
  expect(sent[0]?.body).toEqual({ text: OPTIONS[0] });
  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);
  expect(textsOf(screen)).toContain(OPTIONS[0]);
});

it('dvojí ťuknutí za sebou pošle jednu zprávu', async () => {
  let release: () => void = () => undefined;
  const hold = new Promise<void>((resolve) => (release = resolve));
  const { screen, server } = await conversation([withReplies(1, OPTIONS)], async () => {
    await hold;

    return { status: 200, body: entry(9, 'tradesman', OPTIONS[0] ?? '') };
  });
  const first = buttonNamed(screen, OPTIONS[0] ?? '');

  await tap(first);
  // Nabídka zmizela hned, druhé ťuknutí není kam; i opožděné volání téhož tlačítka nic nepošle.
  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);
  await act(async () => first?.props.onPress?.());
  await act(async () => release());
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
});

it('když zpráva neodejde, možnosti se vrátí a jdou ťuknout znovu', async () => {
  const { screen } = await conversation([withReplies(1, OPTIONS)], () => ({ status: 500, body: { message: 'Chyba serveru.' } }));

  await tap(buttonNamed(screen, OPTIONS[0] ?? ''));
  await settle();

  expect(quickButtons(screen).every((button) => button !== undefined)).toBe(true);
});

it('psaní do lišty možnosti nezruší, zůstanou do odeslání', async () => {
  const { screen } = await conversation([withReplies(1, OPTIONS)]);

  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Radši…'));

  expect(quickButtons(screen).every((button) => button !== undefined)).toBe(true);
});

it('příloha řemeslníka bez textu po otázce Báry nabídku zruší', async () => {
  const attachment = { ...entry(2, 'tradesman', null), kind: 'attachment' };
  const { screen } = await conversation([withReplies(1, OPTIONS), attachment]);

  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);
});

it('ťuknutí při rozepsaném textu pošle jen možnost a text v poli zůstane', async () => {
  const { screen, server } = await conversation([withReplies(1, OPTIONS)]);

  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Radši…'));
  await tap(buttonNamed(screen, OPTIONS[1] ?? ''));
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH).map((call) => call.body)).toEqual([{ text: OPTIONS[1] }]);
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('Radši…');
});

it('když z pole zrovna odchází zpráva, ťuknutí nic nepošle a nabídka zůstane', async () => {
  let release: () => void = () => undefined;
  const hold = new Promise<void>((resolve) => (release = resolve));
  const { screen, server } = await conversation([withReplies(1, OPTIONS)], async () => {
    await hold;

    return { status: 200, body: entry(9, 'tradesman', 'Radši napíšu sám.') };
  });

  await typeAndSend(screen, 'Radši napíšu sám.');
  await tap(buttonNamed(screen, OPTIONS[0] ?? ''));
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(quickButtons(screen).every((button) => button !== undefined)).toBe(true);
  await act(async () => release());
});

it('s kartou připojenou k liště nabídka není; po odpojení je zase', async () => {
  const part = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' };
  const card = {
    id: 'p-time', status: 'pending', free_text_field: 'text', requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [], type: 'question',
    payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 4, parts: [part], held_parts: [part] }, answer_options: [{ option: 'confirm' }],
  };
  const { screen } = await open(
    (call) => ({ status: 200, body: call.path.endsWith('/entries') ? { entries: [] } : page([withReplies(1, OPTIONS)], { changes: null }) }),
    (call) => ({ status: 200, body: { proposals: call.path.startsWith(PROPOSALS_PATH) ? [card] : [] } }),
  );
  const frame = () => touchableOf(screen).find((node) => node.props.accessibilityHint === proposalTexts.reply.attachHint || node.props.accessibilityHint === proposalTexts.reply.detachHint);

  await tap(frame());
  await settle();
  expect(quickButtons(screen)).toEqual([undefined, undefined, undefined]);

  await tap(frame());
  await settle();
  expect(quickButtons(screen).every((button) => button !== undefined)).toBe(true);
});

it('dokud Bára větu dořekne, tlačítka nejsou; po dořeknutí jsou', async () => {
  const row = (speaking: boolean) => <AssistantRow text={QUESTION} complete speaking={speaking} onDone={() => undefined} quickReplies={{ replies: OPTIONS, busy: false, onReply: () => undefined }} />;

  const talking = await renderNative(row(true));
  expect(quickButtons(talking)).toEqual([undefined, undefined, undefined]);
  const quiet = await renderNative(row(false));
  expect(quickButtons(quiet).every((button) => button !== undefined)).toBe(true);
});
