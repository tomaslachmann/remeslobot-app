import { afterEach, beforeEach, expect, it, vi } from 'vitest';

/* Napojení na `expo-notifications` (#304): nativní token zařízení, událost o něm a sestavení bez oznámení. */

const native = vi.hoisted(() => ({ status: 'granted', listener: null as ((token: { data: string }) => void) | null, removed: 0, tokenReads: 0 }));
vi.mock('expo-notifications', () => ({
  getPermissionsAsync: async () => ({ granted: native.status === 'granted', status: native.status }),
  requestPermissionsAsync: async () => ({ granted: native.status === 'granted', status: native.status }),
  getDevicePushTokenAsync: async () => {
    native.tokenReads++;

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
  Object.assign(native, { status: 'granted', listener: null, removed: 0, tokenReads: 0 });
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

it('nezeptaný telefon není odmítnutý', async () => {
  const { notificationsPermission } = await phone();
  native.status = 'undetermined';
  expect(await notificationsPermission()).toBe('unasked');
  native.status = 'denied';
  expect(await notificationsPermission()).toBe('denied');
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
