import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { fakeServices } from '../../testSupport/fakeServices';
import { resetNativeSystem } from '../../testSupport/nativeMock';
import { renderNative, touchableOf, unmountAll, visibleToReaderOf } from '../../testSupport/renderNative';
import { provideServices } from '../../testSupport/servicesMock';
import { PhoneCodeScreen } from './PhoneCodeScreen';

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('../../testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', async () => (await import('../../testSupport/nativeMock')).routerMock);
vi.mock('../../services/ServicesContext', async () => (await import('../../testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Server, který na nové poslání kódu odpoví kódem o `codeLength` číslicích. */
function serverSending(codeLength: number) {
  provideServices(fakeServices(() => ({ status: 202, body: { code_length: codeLength, expires_in: 600, resend_after: 60 } })).services);
}

const codeField = (screen: TestInstance) => visibleToReaderOf(screen).find((node) => node.props.accessibilityLabel === 'Kód z SMS');

/** Napíše do pole kódu víc číslic, než se vejde, a vrátí, kolik jich pole přijalo. */
async function acceptedDigits(screen: TestInstance) {
  await act(async () => codeField(screen)?.props.onChangeText('123456789012'));

  return String(codeField(screen)?.props.value).length;
}

const renderScreen = (codeLength: number) =>
  renderNative(<PhoneCodeScreen purposeName="signIn" phone="+420603118427" sent={{ resendAfter: 0, codeLength }} />);

it.each([4, 8])('pole kódu přijme právě tolik číslic, kolik hlásí server (%i)', async (codeLength) => {
  serverSending(codeLength);

  expect(await acceptedDigits(await renderScreen(codeLength))).toBe(codeLength);
});

it('po „Poslat znovu“ přijme pole kódu tolik číslic, kolik hlásí nová odpověď serveru', async () => {
  serverSending(8);
  const screen = await renderScreen(4);
  const sendAgain = touchableOf(screen).find((node) => node.props.accessibilityRole === 'button' && node.props.accessibilityLabel === 'Poslat znovu');
  expect(sendAgain?.props.disabled).toBe(false);

  await act(async () => {
    sendAgain?.props.onPress();
    // Pojistka: odpověď falešného serveru doběhne v mikroúlohách, časovač přijde až po ní.
    await new Promise((resolve) => setTimeout(resolve, 0));
  });

  expect(await acceptedDigits(screen)).toBe(8);
});
