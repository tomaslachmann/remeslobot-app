import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, rerenderNative, touchableOf, textsOf, unmountAll } from '@/testSupport/renderNative';
import { AssistantRow } from './AssistantRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const row = (speaking: boolean, blocked?: string) => (
  <AssistantRow
    text="Mám ji poslat?"
    complete
    speaking={speaking}
    onDone={() => undefined}
    onReadAloud={() => undefined}
    readAloudBlocked={blocked}
    quickReplies={{ replies: ['Pošli ji.'], busy: false, onReply: () => undefined }}
  />
);

it('„Přečíst nahlas“ se ukáže, až parťák větu dopíše, a stojí před rychlými odpověďmi', async () => {
  const screen = await renderNative(row(true));
  const buttons = () => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel);
  expect(buttons()).toEqual([]);

  await rerenderNative(row(false));

  expect(buttons()).toEqual(['Přečíst nahlas', 'Pošli ji.']);
});

it('zablokované čtení ukáže důvod oku i čtečce, každému jednou, a po uvolnění důvod zmizí (#2471)', async () => {
  const reason = 'Útrata za AI dosáhla tvrdého stropu.';
  const screen = await renderNative(row(false, reason));

  expect(buttonNamed(screen, 'Přečíst nahlas')?.props).toMatchObject({ disabled: true, accessibilityState: { disabled: true }, accessibilityHint: reason });
  expect(textsOf(screen)).toContain(reason);
  const shown = screen.queryAll((node) => node.type === 'Text' && node.props.children === reason);
  expect(shown.map(({ props }) => [props.accessibilityElementsHidden, props.importantForAccessibility])).toEqual([[true, 'no-hide-descendants']]);

  await rerenderNative(row(false));

  expect(buttonNamed(screen, 'Přečíst nahlas')?.props).toMatchObject({ disabled: false, accessibilityState: { disabled: false }, accessibilityHint: undefined });
  expect(textsOf(screen)).not.toContain(reason);
});
