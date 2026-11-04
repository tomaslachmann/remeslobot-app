import { afterEach, expect, it, vi } from 'vitest';
import { accessibleOf, byType, renderNative, unmountAll } from '../../../testSupport/renderNative';
import { Progress } from './Progress';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);

afterEach(unmountAll);

it('čtečka přečte průběh jako ukazatel s popiskem a hotovými procenty', async () => {
  const [bar] = accessibleOf(await renderNative(<Progress kind="split" done={43400} total={58530} label="Zaplaceno z nabídky" />));

  expect(bar.props).toMatchObject({
    accessibilityRole: 'progressbar',
    accessibilityLabel: 'Zaplaceno z nabídky',
    accessibilityValue: { min: 0, max: 100, now: 74 },
  });
});

it.each([
  [45, 100, 0.45],
  [0, 100, 0],
  [120, 100, 1],
])('hotovo %i z %i vyplní %d délky, zbytek zůstane prázdný', async (done, total, share) => {
  const [bar] = accessibleOf(await renderNative(<Progress kind="line" done={done} total={total} label="Kroky" />));
  const [value, rest] = byType(bar, 'View');

  expect(value.props.style.flex).toBeCloseTo(share, 10);
  expect(rest.props.style.flex).toBeCloseTo(1 - share, 10);
});
