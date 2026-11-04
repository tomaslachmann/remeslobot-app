import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Services } from '../../services/createServices';
import { fakeServer } from '../../testSupport/fakeServer';
import { resetNativeSystem } from '../../testSupport/nativeMock';
import { byType, renderNative, touchableOf, unmountAll } from '../../testSupport/renderNative';
import { PhoneCodeScreen } from './PhoneCodeScreen';

const services = vi.hoisted(() => ({ current: undefined as Services | undefined }));

vi.mock('react-native', async () => (await import('../../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('../../testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', () => ({ useRouter: () => ({ push: () => undefined }) }));
vi.mock('../../services/ServicesContext', () => ({ useServices: () => services.current }));

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Server, který na nové poslání kódu odpoví kódem o `codeLength` číslicích. */
function serverSending(codeLength: number) {
  const server = fakeServer(() => ({ status: 202, body: { code_length: codeLength, expires_in: 600, resend_after: 60 } }));
  // Obrazovka ze služeb potřebuje jen klienta API a UUID pro idempotenční klíč.
  services.current = { api: server.api, newUuid: () => '0190d2c4-5f6e-7000-8000-000000000001' } as Services;
}

const codeField = (screen: TestInstance) => byType(screen, 'TextInput')[0];

/** Napíše do pole kódu víc číslic, než se vejde, a vrátí, kolik jich pole přijalo. */
async function acceptedDigits(screen: TestInstance) {
  await act(async () => codeField(screen)?.props.onChangeText('123456789012'));

  return String(codeField(screen)?.props.value).length;
}

/** Políčka kódu: řádek, který čtečka přeskočí, protože kód čte z jednoho pole. */
const codeCellsOf = (screen: TestInstance) => screen.queryAll((node) => node.props.accessibilityElementsHidden === true)[0]?.children.length;

const renderScreen = (codeLength: number) =>
  renderNative(<PhoneCodeScreen purposeName="signIn" phone="+420603118427" sent={{ resendAfter: 0, codeLength }} />);

it.each([4, 8])('obrazovka kódu s %i číslicemi podle odpovědi serveru má tolik políček a víc číslic nepřijme', async (codeLength) => {
  serverSending(codeLength);
  const screen = await renderScreen(codeLength);

  expect(codeCellsOf(screen)).toBe(codeLength);
  expect(await acceptedDigits(screen)).toBe(codeLength);
});

it('po „Poslat znovu“ vezme obrazovka počet číslic z nové odpovědi serveru', async () => {
  serverSending(8);
  const screen = await renderScreen(4);
  const sendAgain = touchableOf(screen).find((node) => node.props.accessibilityRole === 'button' && node.props.accessibilityLabel === 'Poslat znovu');
  expect(sendAgain?.props.disabled).toBe(false);

  await act(async () => {
    sendAgain?.props.onPress();
    // Odpověď falešného serveru doběhne přes fetch a čtení těla, ne v jednom kroku.
    await new Promise((resolve) => setTimeout(resolve, 0));
  });

  expect(codeCellsOf(screen)).toBe(8);
  expect(await acceptedDigits(screen)).toBe(8);
});
