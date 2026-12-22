import { createElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { byType, renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { RegistrationFlowProvider } from '../RegistrationFlow';
import { RegistrationDocumentScreen } from './RegistrationDocumentScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', async () => ({
  ...(await import('@/testSupport/nativeMock')).routerMock,
  useLocalSearchParams: () => ({ name: 'terms' }),
  Redirect: (props: { href: string }) => createElement('Redirect', props),
}));
// Vykreslení Markdownu je nativní knihovna; tady se dokument neukáže.
vi.mock('@/ui/markdown/Markdown', () => ({ Markdown: 'Markdown' }));
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  provideServices(fakeServices(() => ({ status: 404 })).services);
});
afterEach(unmountAll);

const openWithoutTexts = () =>
  renderNative(
    <RegistrationFlowProvider>
      <RegistrationDocumentScreen />
    </RegistrationFlowProvider>,
  );

it('bez načtených textů se vrátí na souhlasy, které jsou pod dokumentem', async () => {
  const screen = await openWithoutTexts();

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
  expect(byType(screen, 'Redirect')).toHaveLength(0);
});

it('obnovený dokument, pod kterým nic není, přesměruje na souhlasy', async () => {
  nativeSystem.canGoBack = false;
  const screen = await openWithoutTexts();

  expect(nativeSystem.navigations).toEqual([]);
  expect(byType(screen, 'Redirect').map((redirect) => redirect.props.href)).toEqual(['/(auth)/consents']);
});
