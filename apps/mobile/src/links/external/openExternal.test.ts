import { afterEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { openExternal } from './openExternal';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

afterEach(() => vi.restoreAllMocks());

it('odkaz předá systému', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);

  await openExternal('tel:+420777123456');

  expect(openURL).toHaveBeenCalledExactlyOnceWith('tel:+420777123456');
});

it('když odkaz otevřít nejde, slib se splní a odmítnutí nezůstane neošetřené', async () => {
  vi.spyOn(Linking, 'openURL').mockRejectedValue(new Error('No app'));

  await expect(openExternal('geo:0,0')).resolves.toBeUndefined();
});
