import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { byLabel, byType, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { minimumTouchTarget } from '@/ui/theme';
import { ThinkingTrace } from './ThinkingTrace';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const THOUGHT = 'V deníku je má **29. 10.** Splatnost dám 14 dní.';
const render = (arriving = false) => renderNative(<ThinkingTrace label="Přemýšlela 6 s" showHint="Ukáže, nad čím přemýšlela." thought={THOUGHT} arriving={arriving} />);
const toggle = (screen: Awaited<ReturnType<typeof render>>) => byLabel(screen, 'Přemýšlela 6 s');

it('sbalené ukáže jen řádek a čtečka slyší tlačítko se stavem sbaleno a nápovědou', async () => {
  const screen = await render();

  expect(textsOf(screen)).toEqual(['Přemýšlela 6 s']);
  expect(toggle(screen)?.props).toMatchObject({ accessibilityRole: 'button', accessibilityState: { expanded: false }, accessibilityHint: 'Ukáže, nad čím přemýšlela.' });
});

it('ťuknutí ukáže celé přemýšlení bez značek a stav rozbaleno, další ťuknutí ho schová', async () => {
  const screen = await render();

  await tap(toggle(screen));
  expect(textsOf(screen)).toContain('V deníku je má 29. 10. Splatnost dám 14 dní.');
  expect(toggle(screen)?.props.accessibilityState).toEqual({ expanded: true });
  expect(toggle(screen)?.props.accessibilityHint).toBeUndefined();

  await tap(toggle(screen));
  expect(textsOf(screen)).toEqual(['Přemýšlela 6 s']);
});

it('plocha pro ťuknutí má aspoň 44 bodů', async () => {
  const screen = await render();

  expect(toggle(screen)?.props.style.minHeight).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('text nemá omezený počet řádků: velké písmo nic nezkrátí', async () => {
  const screen = await render();
  await tap(toggle(screen));

  expect(byType(screen, 'Text').every((node) => node.props.numberOfLines === undefined)).toBe(true);
});

it('záznam z historie stojí v klidu, jen právě doběhlé vyjede', async () => {
  await render(false);
  expect(nativeSystem.transitions.size).toBe(0);
  await unmountAll();

  await render(true);
  expect(nativeSystem.transitions.size).toBe(1);
});

it('s „Omezit pohyb“ se ani právě doběhlé nehýbe', async () => {
  nativeSystem.reduceMotion = true;
  await render(true);

  expect(nativeSystem.timings).toBe(0);
});
