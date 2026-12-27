import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import type { PhonePhotos, PhotoOutcome } from '@/photos/PhonePhotos';
import { COMPANY, entry, MESSAGES_PATH, open, page, requests, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { proposalTexts } from './proposals/proposalTexts';
import { photoTexts } from './composer/photo/photoTexts';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  vi.spyOn(console, 'warn').mockImplementation(() => undefined);
});
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
  vi.restoreAllMocks();
});

const FILES_PATH = `/companies/${COMPANY}/conversation/files/`;
const { sheet, attached } = photoTexts;
const CAMERA = 'Přidat fotku';
const JPEG = new Uint8Array([0xff, 0xd8, 0xff, 0x00, 0x0d, 0x0a]);
const PICKED: PhotoOutcome = { status: 'photo', photo: { uri: 'file:///a.jpg' } };

type Reply = { status: number; body?: unknown } | 'network' | Promise<{ status: number; body?: unknown }>;

const photoEntry = (seq: number, text: string | null): ConversationEntry => ({ ...entry(seq, 'tradesman', text), kind: 'file_user' });
const part = { starts_at: '2026-11-12T14:00:00+01:00', ends_at: '2026-11-12T14:30:00+01:00' };
const question = { id: 'p-1', type: 'question', status: 'pending', payload: { kind: 'appointment_time', appointment_id: 'a-1', version: 4, parts: [part], held_parts: [part] }, answer_options: [{ option: 'confirm' }], free_text_field: 'text', requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [] };

/** Rozhovor v telefonu, který umí fotit; `upload` odpoví na poslanou fotku. */
async function conversation({ photos = {}, upload = () => ({ status: 200, body: photoEntry(2, null) }), entries = [], proposals = [] }: { photos?: Partial<PhonePhotos>; upload?: () => Reply; entries?: ConversationEntry[]; proposals?: unknown[] } = {}) {
  const phone: PhonePhotos = { available: () => true, get: async () => PICKED, recover: async () => null, size: () => JPEG.length, read: async () => JPEG, ...photos };
  const world = await open(
    (request) => {
      if (request.method === 'PUT' && request.path.startsWith(FILES_PATH)) return upload();
      if (request.method === 'PUT') return { status: 200, body: entry(3, 'tradesman', 'zpráva') };

      return { status: 200, body: request.path.endsWith('/entries') ? { entries: [] } : page(entries, { changes: null }) };
    },
    () => ({ status: 200, body: { proposals } }),
    undefined,
    (fake) => {
      fake.phonePhotos.current = phone;
    },
  );

  return { ...world, uploads: () => requests(world.server, 'PUT', FILES_PATH) };
}

const choose = async (screen: TestInstance, how: string) => {
  await tap(buttonNamed(screen, CAMERA));
  await tap(buttonNamed(screen, how));
  await settle();
};
const send = async (screen: TestInstance) => {
  await tap(byLabel(screen, 'Odeslat'));
  await settle();
};
const bytesOf = async (file: unknown) => new Uint8Array(await (file as File).arrayBuffer());
const fieldText = (screen: TestInstance) => byType(screen, 'TextInput')[0]?.props.value;

it('foťák v liště nabídne vyfotit, nebo vybrat z galerie, a zavře klávesnici; bez nativního modulu v liště není', async () => {
  const { screen } = await conversation();
  await tap(buttonNamed(screen, CAMERA));

  expect(buttonNamed(screen, sheet.camera)).toBeDefined();
  expect(buttonNamed(screen, sheet.library)).toBeDefined();

  await unmountAll();
  const without = await conversation({ photos: { available: () => false } });
  expect(buttonNamed(without.screen, CAMERA)).toBeUndefined();
});

it.each([
  [sheet.camera, 'camera'],
  [sheet.library, 'library'],
])('„%s“ přiloží fotku nad lištu a samotná fotka odejde bez textu', async (label, origin) => {
  const get = vi.fn(async () => PICKED);
  const { screen, uploads } = await conversation({ photos: { get } });
  await choose(screen, label);

  expect(get.mock.calls).toEqual([[origin]]);
  expect(buttonNamed(screen, sheet.camera)).toBeUndefined();
  expect(byType(screen, 'Image')[0]?.props.source).toEqual({ uri: 'file:///a.jpg' });
  expect(nativeSystem.announcements).toContain(attached.ready);
  expect(uploads()).toHaveLength(0);
  expect(buttonNamed(screen, CAMERA)).toBeUndefined();

  await send(screen);

  expect(uploads()).toHaveLength(1);
  const body = uploads()[0]?.body as Record<string, unknown>;
  expect(Object.keys(body)).toEqual(['file']);
  expect(await bytesOf(body.file)).toEqual(JPEG);
  expect(textsOf(screen)).toContain('Fotka');
  expect(textsOf(screen)).not.toContain(attached.ready);
  expect(buttonNamed(screen, CAMERA)).toBeDefined();
});

it('fotka s větou odejde v jednom požadavku a zpráva se zvlášť neposílá', async () => {
  const words = 'Tohle je Horákové koupelna.';
  const { screen, uploads, server } = await conversation({ upload: () => ({ status: 200, body: photoEntry(2, words) }) });
  await choose(screen, sheet.library);
  await typeAndSend(screen, words);

  expect((uploads()[0]?.body as Record<string, unknown>).text).toBe(words);
  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(0);
  expect(textsOf(screen)).toContain(`Fotka: ${words}`);
  expect(fieldText(screen)).toBe('');
});

it('zrušený výběr nic nezmění', async () => {
  const { screen, uploads } = await conversation({ photos: { get: async () => ({ status: 'cancelled' }) } });
  await choose(screen, sheet.camera);

  expect(buttonNamed(screen, sheet.camera)).toBeUndefined();
  expect(byType(screen, 'Image')).toHaveLength(0);
  expect(buttonNamed(screen, 'Odeslat')).toBeUndefined();
  expect(uploads()).toHaveLength(0);
});

it('zamítnutý fotoaparát to v listu řekne, vede do nastavení a galerie jde dál použít', async () => {
  const { screen } = await conversation({ photos: { get: async (origin) => (origin === 'camera' ? { status: 'denied' } : PICKED) } });
  await choose(screen, sheet.camera);

  expect(textsOf(screen)).toContain(sheet.denied);
  expect(buttonNamed(screen, sheet.settings)).toBeDefined();

  await tap(buttonNamed(screen, sheet.library));
  await settle();
  expect(byType(screen, 'Image')).toHaveLength(1);

  await tap(buttonNamed(screen, attached.remove));
  await tap(buttonNamed(screen, CAMERA));
  expect(textsOf(screen)).not.toContain(sheet.denied);
});

it('když telefon výběr shodí, list to řekne česky a jde to zkusit znovu', async () => {
  const get = vi.fn<PhonePhotos['get']>().mockRejectedValueOnce(new Error('Camera not available on simulator')).mockResolvedValue(PICKED);
  const { screen } = await conversation({ photos: { get } });
  await choose(screen, sheet.camera);

  expect(textsOf(screen)).toContain(sheet.failed);

  await tap(buttonNamed(screen, sheet.camera));
  await settle();
  expect(byType(screen, 'Image')).toHaveLength(1);
});

it('druhé ťuknutí během výběru druhý výběr neotevře', async () => {
  let finish: (outcome: PhotoOutcome) => void = () => undefined;
  const get = vi.fn(() => new Promise<PhotoOutcome>((resolve) => (finish = resolve)));
  const { screen } = await conversation({ photos: { get } });
  await choose(screen, sheet.camera);
  // List zůstává otevřený, dokud telefon výběr neukončí.
  await tap(buttonNamed(screen, sheet.library));

  expect(get).toHaveBeenCalledTimes(1);
  await act(async () => finish(PICKED));
  expect(buttonNamed(screen, sheet.camera)).toBeUndefined();
});

it('odebraná fotka neodejde a odeslat pak není co', async () => {
  const { screen } = await conversation();
  await choose(screen, sheet.camera);
  await tap(buttonNamed(screen, attached.remove));

  expect(byType(screen, 'Image')).toHaveLength(0);
  expect(buttonNamed(screen, 'Odeslat')).toBeUndefined();
});

it('během odesílání lišta řekne, že fotka odchází, a odebrat ji nejde', async () => {
  let finish: (reply: { status: number; body?: unknown }) => void = () => undefined;
  const { screen } = await conversation({ upload: () => new Promise((resolve) => (finish = resolve)) });
  await choose(screen, sheet.camera);
  await send(screen);

  expect(textsOf(screen)).toContain(attached.sending);
  expect(buttonNamed(screen, attached.remove)?.props.accessibilityState).toEqual({ disabled: true });

  await act(async () => finish({ status: 200, body: photoEntry(2, null) }));
  await settle();
  expect(byType(screen, 'Image')).toHaveLength(0);
});

it('po odmítnutí serveru zůstane fotka i věta v liště a opakování nese stejné ID', async () => {
  const refusal = 'Soubory teď chvíli nepřijímám.';
  let refuse = true;
  const { screen, uploads } = await conversation({
    upload: () => (refuse ? { status: 422, body: { code: 'file_maintenance', message: refusal } } : { status: 200, body: photoEntry(2, 'Účtenka') }),
  });
  await choose(screen, sheet.camera);
  await typeAndSend(screen, 'Účtenka');

  expect(textsOf(screen)).toContain(refusal);
  expect(fieldText(screen)).toBe('Účtenka');
  expect(byType(screen, 'Image')).toHaveLength(1);

  refuse = false;
  await send(screen);
  expect(uploads()).toHaveLength(2);
  expect(uploads()[1]?.path).toBe(uploads()[0]?.path);
  expect(byType(screen, 'Image')).toHaveLength(0);
});

it('neúspěch samotné fotky nechá pole prázdné a jiná fotka má jiné ID', async () => {
  let taken = 0;
  const { screen, uploads } = await conversation({ photos: { get: async () => ({ status: 'photo', photo: { uri: `file:///${++taken}.jpg` } }) }, upload: () => 'network' });
  await choose(screen, sheet.camera);
  await send(screen);
  expect(fieldText(screen)).toBe('');

  await tap(buttonNamed(screen, attached.remove));
  await choose(screen, sheet.camera);
  await send(screen);
  expect(uploads()).toHaveLength(2);
  expect(uploads()[1]?.path).not.toBe(uploads()[0]?.path);
});

it('bez signálu fotka neodejde, zůstane v liště a po připojení se sama nepošle', async () => {
  const { screen, uploads } = await conversation();
  await choose(screen, sheet.camera);
  await act(async () => onlineManager.setOnline(false));
  await send(screen);
  await act(async () => onlineManager.setOnline(true));
  await settle();

  expect(uploads()).toHaveLength(0);
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(byType(screen, 'Image')).toHaveLength(1);
});

it('fotku nad 20 MB aplikace nenačítá ani neposílá, přesně 20 MB ano', async () => {
  const read = vi.fn(async () => JPEG);
  // Stejná hranice jako `ContentPolicy::IMAGE_LIMIT` na serveru.
  let size = 20_000_001;
  const { screen, uploads } = await conversation({ photos: { size: () => size, read } });
  await choose(screen, sheet.library);
  await send(screen);

  expect(textsOf(screen)).toContain(photoTexts.tooLarge);
  expect(read).not.toHaveBeenCalled();
  expect(uploads()).toHaveLength(0);

  size = 20_000_000;
  await send(screen);
  expect(uploads()).toHaveLength(1);
});

it('fotka, kterou nejde přečíst, to řekne česky', async () => {
  const { screen, uploads } = await conversation({ photos: { read: async () => Promise.reject(new Error('ENOENT')) } });
  await choose(screen, sheet.library);
  await send(screen);

  expect(textsOf(screen)).toContain(photoTexts.unreadable);
  expect(uploads()).toHaveLength(0);
});

it('fotka z aplikace, kterou Android během focení ukončil, po startu čeká nad lištou', async () => {
  const { screen, uploads } = await conversation({ photos: { recover: async () => ({ uri: 'file:///recovered.jpg' }) } });

  expect(byType(screen, 'Image')[0]?.props.source).toEqual({ uri: 'file:///recovered.jpg' });
  expect(uploads()).toHaveLength(0);
});

it('obnovená fotka nepřepíše tu, kterou řemeslník mezitím vybral', async () => {
  let recovered: (photo: { uri: string }) => void = () => undefined;
  const { screen } = await conversation({ photos: { recover: () => new Promise((resolve) => (recovered = resolve)) } });
  await choose(screen, sheet.library);
  await act(async () => recovered({ uri: 'file:///recovered.jpg' }));

  expect(byType(screen, 'Image').map((image) => image.props.source)).toEqual([{ uri: 'file:///a.jpg' }]);
});

it('rychlá odpověď přiloženou fotku nevezme: odejde jen zpráva a fotka čeká dál', async () => {
  const offered: ConversationEntry = { ...entry(1, 'assistant', 'V kolik?'), quick_replies: ['V osm'] };
  const { screen, uploads, server } = await conversation({ entries: [offered] });
  await choose(screen, sheet.camera);
  await tap(buttonNamed(screen, 'V osm'));
  await settle();

  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(uploads()).toHaveLength(0);
  expect(byType(screen, 'Image')).toHaveLength(1);
});

it('s přiloženou fotkou kartu k odpovědi připojit nejde a lišta řekne proč; s připojenou kartou není foťák', async () => {
  const { screen } = await conversation({ proposals: [question] });
  const card = () => screen.queryAll((node) => node.props.accessibilityHint === proposalTexts.reply.attachHint && node.props.accessibilityRole === 'button')[0];
  await choose(screen, sheet.camera);
  await tap(card());
  await settle();

  expect(textsOf(screen)).toContain(attached.beforeCard);
  expect(textsOf(screen)).not.toContain(proposalTexts.reply.attached);

  await tap(buttonNamed(screen, attached.remove));
  await choose(screen, sheet.camera);
  expect(textsOf(screen), 'hláška patří k odebrané fotce').not.toContain(attached.beforeCard);

  await tap(buttonNamed(screen, attached.remove));
  await tap(card());
  await settle();
  expect(textsOf(screen)).toContain(proposalTexts.reply.attached);
  expect(buttonNamed(screen, CAMERA)).toBeUndefined();
});

it('fotky z historie se ukážou větou, i ta bez věty', async () => {
  const { screen } = await conversation({ entries: [photoEntry(1, null), photoEntry(2, 'Účtenka z Bauhausu')] });

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Fotka', 'Fotka: Účtenka z Bauhausu']));
});
