import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, rerenderNative, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { AssistantRow } from './AssistantRow';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const row = (speaking: boolean) => (
  <AssistantRow
    text="Mám ji poslat?"
    complete
    speaking={speaking}
    onDone={() => undefined}
    onReadAloud={() => undefined}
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
