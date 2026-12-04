import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { resetNativeSystem, setPlatform } from '@/testSupport/nativeMock';
import { mapHref, openMap } from './openMap';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);

beforeEach(() => resetNativeSystem());
afterEach(() => vi.restoreAllMocks());

it('na iOS otevře Mapy Apple, na Androidu Mapy Google, s adresou v jednom parametru', () => {
  expect(mapHref('Dlouhá 12, Kolín', 'ios')).toBe('https://maps.apple.com/?q=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
  expect(mapHref('Dlouhá 12, Kolín', 'android')).toBe('https://www.google.com/maps/search/?api=1&query=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
});

it('adresa od zákazníka do odkazu nic nepřidá, lomítko v čísle popisném zůstane v adrese', () => {
  expect(mapHref('Dlouhá 12&ll=0,0#x?y=1', 'ios')).toBe('https://maps.apple.com/?q=Dlouh%C3%A1%2012%26ll%3D0%2C0%23x%3Fy%3D1');
  expect(mapHref('Vinohradská 1062/58, Praha', 'android')).toBe('https://www.google.com/maps/search/?api=1&query=Vinohradsk%C3%A1%201062%2F58%2C%20Praha');
});

it('otevře mapu podle systému, na kterém aplikace běží', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  setPlatform('android');

  await openMap('Dlouhá 12, Kolín');

  expect(openURL).toHaveBeenCalledExactlyOnceWith('https://www.google.com/maps/search/?api=1&query=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
});

it.each(['', '   '])('prázdnou adresu %o neotevře', async (address) => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);

  await openMap(address);

  expect(openURL).not.toHaveBeenCalled();
});

it('když mapu otevřít nejde, slib se splní a odmítnutí nezůstane neošetřené', async () => {
  vi.spyOn(Linking, 'openURL').mockRejectedValue(new Error('No app'));

  await expect(openMap('Dlouhá 12')).resolves.toBeUndefined();
});
