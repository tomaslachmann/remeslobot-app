import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, unmountAll } from '@/testSupport/renderNative';
import { minimumTouchTarget } from '@/ui/theme';
import { PinnedCard } from './PinnedCard';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

it('je jedno tlačítko aspoň na výšku prstu, čtečka řekne větu i co ťuknutí udělá', async () => {
  const onPress = vi.fn();
  const screen = await renderNative(<PinnedCard message="Mám na tebe otázku." hint="Sjede ke kartě." onPress={onPress} />);
  const pin = buttonNamed(screen, 'Mám na tebe otázku.');

  expect(pin?.props.accessibilityHint).toBe('Sjede ke kartě.');
  expect(pin?.props.style.minHeight).toBeGreaterThanOrEqual(minimumTouchTarget);

  await tap(pin);
  expect(onPress).toHaveBeenCalledTimes(1);
});
