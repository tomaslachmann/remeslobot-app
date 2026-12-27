import { afterEach, beforeEach, expect, it, vi } from 'vitest';

/* Napojení na `expo-notifications` (#304): nativní token zařízení, událost o něm a sestavení bez oznámení. */

const native = vi.hoisted(() => ({ os: 'ios', status: 'granted', canAskAgain: true, listener: null as ((token: { data: string }) => void) | null, removed: 0, tokenReads: 0, calls: [] as unknown[] }));
const permission = async () => ({ granted: native.status === 'granted', status: native.status, canAskAgain: native.canAskAgain });
vi.mock('react-native', () => ({ Platform: { get OS() { return native.os; } } }));
vi.mock('expo-notifications', () => ({
  AndroidImportance: { HIGH: 6 },
  setNotificationChannelAsync: async (...channel: unknown[]) => void native.calls.push(channel),
  getPermissionsAsync: () => permission(),
  requestPermissionsAsync: () => {
    native.calls.push('request');

    return permission();
  },
  getDevicePushTokenAsync: async () => {
    native.tokenReads++;
    native.calls.push('token');

    return { type: 'ios', data: 'apns-1' };
  },
  addPushTokenListener: (listener: (token: { data: string }) => void) => {
    native.listener = listener;

    return { remove: () => native.removed++ };
  },
}));

const load = () => import('./notificationsAccess');

beforeEach(() => {
  vi.resetModules();
  Object.assign(native, { os: 'ios', status: 'granted', canAskAgain: true, listener: null, removed: 0, tokenReads: 0, calls: [] });
});
afterEach(() => vi.unstubAllEnvs());

/** Modul se načítá znovu, proto se zjišťování nativních modulů nastaví v téže kopii. */
async function phone(installed = true) {
  (await import('@/access/nativeAccess')).installNativeProbe(() => installed);

  return load();
}

it('token dá jen telefon s povolenými oznámeními', async () => {
  const { phonePush } = await phone();
  expect(await phonePush.token()).toBe('apns-1');

  native.status = 'denied';
  expect(await phonePush.token()).toBeNull();
});

it('po povolení si řekne o token, po odmítnutí ne', async () => {
  const { notificationsAccess } = await phone();
  native.status = 'denied';
  expect(await notificationsAccess.request()).toBe('denied');
  expect(native.tokenReads).toBe(0);

  native.status = 'granted';
  expect(await notificationsAccess.request()).toBe('granted');
  expect(native.tokenReads).toBe(1);
});

it.each([
  ['nezeptaný iPhone', 'undetermined', true, 'unasked'],
  ['nezeptaný Android 13 a novější, který hlásí „denied“', 'denied', true, 'unasked'],
  ['odmítnutý telefon', 'denied', false, 'denied'],
  ['povolený telefon', 'granted', true, 'granted'],
])('%s', async (_case, status, canAskAgain, expected) => {
  const { notificationsPermission } = await phone();
  Object.assign(native, { status, canAskAgain });

  expect(await notificationsPermission()).toBe(expected);
});

const CHANNEL = ['cards', { name: 'Karty a upozornění od Báry', importance: 6 }];

it('Android má kanál dřív než dotaz i dřív než čtení tokenu, iPhone ho nemá', async () => {
  const { notificationsAccess, phonePush } = await phone();
  native.os = 'android';
  await notificationsAccess.request();
  expect(native.calls).toEqual([CHANNEL, 'request', 'token']);

  native.calls = [];
  await phonePush.token();
  expect(native.calls).toEqual([CHANNEL, 'token']);

  native.os = 'ios';
  native.calls = [];
  await notificationsAccess.request();
  expect(native.calls).toEqual(['request', 'token']);
});

it('token ohlášený systémem se předá dál, po odhlášení odběru už ne', async () => {
  const { phonePush } = await phone();
  const heard: string[] = [];
  const stop = phonePush.onToken((token) => heard.push(token));
  await vi.waitFor(() => expect(native.listener).not.toBeNull());
  native.listener?.({ data: 'apns-2' });
  stop();

  expect(heard).toEqual(['apns-2']);
  expect(native.removed).toBe(1);
});

it('odběr zrušený dřív, než se balíček načte, nevznikne', async () => {
  const { phonePush } = await phone();
  phonePush.onToken(() => undefined)();
  await import('expo-notifications');
  await Promise.resolve();

  expect(native.listener).toBeNull();
});

it.each([
  ['bez nativního modulu', false, ''],
  ['s EXPO_PUBLIC_PUSH=off', true, 'off'],
])('sestavení %s oznámení nenabídne a token nemá', async (_case, installed, env) => {
  vi.stubEnv('EXPO_PUBLIC_PUSH', env);
  const { notificationsAccess, phonePush } = await phone(installed);

  expect(notificationsAccess.available()).toBe(false);
  expect(await phonePush.token()).toBeNull();
  phonePush.onToken(() => undefined);
  await import('expo-notifications');
  await Promise.resolve();
  expect(native.listener).toBeNull();
});
