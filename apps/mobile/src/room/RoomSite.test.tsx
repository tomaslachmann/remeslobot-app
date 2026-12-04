import { expect, it, vi } from 'vitest';
import { Linking } from 'react-native';
import { buttonNamed, tap, textsOf } from '@/testSupport/renderNative';
import { bathroom, choose, openRoom as open, room, serveRoom as serve, setUpRoomScreen } from '@/testSupport/roomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

/*
 * Místnost zúžená na zakázku s místem realizace (#867): adresa je tlačítko pod filtrem a ťuknutí na ni
 * otevře mapu telefonu (#886). Celá místnost a zakázka bez místa tlačítko nemají.
 */
const ADDRESS = 'Dlouhá 12, Kolín (neověřená adresa)';
const withSite = { ...room, jobs: room.jobs.map((job) => (job.id === bathroom ? { ...job, site: { address: 'Dlouhá 12, Kolín', verified: false } } : job)) };

it('zúžená na zakázku s místem realizace: ťuknutí na adresu otevře mapu', async () => {
  const openURL = vi.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  serve(undefined, withSite);
  const screen = await open();

  await choose(screen, 'Koupelna 2024');
  await tap(buttonNamed(screen, ADDRESS));

  expect(openURL).toHaveBeenCalledExactlyOnceWith('https://maps.apple.com/?q=Dlouh%C3%A1%2012%2C%20Kol%C3%ADn');
  expect(buttonNamed(screen, ADDRESS)?.props.accessibilityHint).toBe('Otevře adresu v mapě');
  expect(textsOf(screen)).toContain('Místnost · zúženo na Koupelna 2024');
});

it('celá místnost a zakázka bez místa tlačítko na mapu nemají', async () => {
  serve(undefined, withSite);
  const screen = await open();

  expect(buttonNamed(screen, ADDRESS)).toBeUndefined();

  await choose(screen, 'Podlaha 2026');

  expect(buttonNamed(screen, ADDRESS)).toBeUndefined();
});
