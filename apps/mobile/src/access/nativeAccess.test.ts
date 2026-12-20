import { expect, it, vi } from 'vitest';
import { installNativeProbe, nativeAccess } from './nativeAccess';

it('bez nativního modulu druh není dostupný, s ním ano', () => {
  const request = vi.fn(async () => ({ granted: true }));

  expect(nativeAccess('Calendar', request, () => false).available()).toBe(false);
  expect(nativeAccess('Calendar', request, (name) => name === 'Calendar').available()).toBe(true);
  expect(request).not.toHaveBeenCalled();
});

it('dokud aplikace nezjišťování nastaví, druh dostupný není; pak ho řídí nastavené zjišťování', () => {
  const kind = nativeAccess('Calendar', async () => ({ granted: true }));
  expect(kind.available()).toBe(false);

  installNativeProbe((name) => name === 'Calendar');
  expect(kind.available()).toBe(true);
  installNativeProbe(() => false);
});

it('souhlas systému je granted, zamítnutí denied', async () => {
  expect(await nativeAccess('Calendar', async () => ({ granted: true }), () => true).request()).toBe('granted');
  expect(await nativeAccess('Calendar', async () => ({ granted: false }), () => true).request()).toBe('denied');
});
