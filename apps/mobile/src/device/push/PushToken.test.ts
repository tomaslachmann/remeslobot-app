import { expect, it } from 'vitest';
import { memoryStore } from '@/testSupport/fakeServer';
import { PushToken, type PhonePush } from './PushToken';

/* Push token pro registraci zařízení (#304): co se pošle, když telefon token dá, nedá nebo neodpoví. */

const phone = (token: PhonePush['token']): PhonePush => ({ token, onToken: () => () => undefined });

it('povolený telefon dá svůj token, telefon bez povolení nic, i když token dřív měl', async () => {
  const store = memoryStore();

  expect(await new PushToken(phone(async () => 'apns-1'), store).current()).toBe('apns-1');
  expect(await new PushToken(phone(async () => null), store).current()).toBeNull();

  const broken = phone(() => Promise.reject(new Error('SERVICE_NOT_AVAILABLE')));
  expect(await new PushToken(broken, store).current(), 'po vypnutí se starý token nevrátí ani při chybě').toBeNull();
});

it.each<[string, PhonePush['token']]>([
  ['chyba APNs nebo FCM', () => Promise.reject(new Error('SERVICE_NOT_AVAILABLE'))],
  ['telefon bez odpovědi', () => new Promise(() => undefined)],
])('%s: platí poslední známý token i po restartu aplikace, bez něj nic', async (_case, token) => {
  const store = memoryStore();
  expect(await new PushToken(phone(token), store, 1).current()).toBeNull();

  await new PushToken(phone(async () => 'apns-1'), store).current();
  expect(await new PushToken(phone(token), store, 1).current()).toBe('apns-1');
});
