import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { BiometricLock, type BiometricKind, type BiometricOutcome, type Biometrics } from '@/biometrics/BiometricLock';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { UnlockSection } from './UnlockSection';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Přepínač odemykání aplikace v Účtu (#1632, otázka 4 v #210): zapnutí se ověří, vypnutí platí od dalšího startu. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const PREFERENCE = 'biometric.unlock';

/** Biometrika telefonu; `outcome` je výsledek dalšího dotazu a `prompts` kolikrát se systém ptal. */
function phone(kind: BiometricKind | null, outcome: BiometricOutcome = 'success') {
  const biometrics = {
    outcome,
    prompts: 0,
    availableKind: async () => kind,
    authenticate: async () => {
      biometrics.prompts++;

      return biometrics.outcome;
    },
  };

  return biometrics satisfies Biometrics & { outcome: BiometricOutcome; prompts: number };
}

async function open(biometrics: Biometrics, preference?: 'enabled' | 'declined') {
  const { services, store } = fakeServices(() => ({ status: 200, body: me }));
  if (preference !== undefined) await store.set(PREFERENCE, preference);
  const lock = new BiometricLock(store, biometrics, services.session);
  provideServices({ ...services, biometricLock: lock });
  await services.session.signedIn('t-1');
  await lock.prepare();
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <UnlockSection />
    </QueryClientProvider>,
  );
  await settle();
  const toggle = () => touchableOf(screen).find((node) => node.props.accessibilityRole === 'switch');

  return { screen, store, lock, toggle, services };
}

/** Další start aplikace: nový zámek nad stejným úložištěm, ve stavu odemčená/zamčená brána. */
async function restart(store: Awaited<ReturnType<typeof open>>['store'], biometrics: Biometrics, session: Awaited<ReturnType<typeof open>>['services']['session']) {
  const lock = new BiometricLock(store, biometrics, session);
  await lock.prepare();

  return lock.getGate();
}

it('telefon bez biometriky oddíl vůbec nemá', async () => {
  const { screen, toggle } = await open(phone(null), 'declined');

  expect(toggle()).toBeUndefined();
  expect(textsOf(screen)).toEqual([]);
});

it('zapnuté odemykání ukáže zapnutý přepínač a větu, co se stane po vypnutí; čtečka řekne stav', async () => {
  const { screen, toggle } = await open(phone('faceId'), 'enabled');

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Odemykání', 'Odemykat Face ID', 'Když to vypneš, aplikace se příště otevře bez ověření.']));
  expect(toggle()?.props.accessibilityLabel).toBe('Odemykat Face ID');
  expect(toggle()?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header').map((node) => node.children.join(''))).toEqual(['Odemykání']);
});

it('vypnutí se neptá systému a další start je bez ověření', async () => {
  const biometrics = phone('faceId');
  const { toggle, store, services, lock } = await open(biometrics, 'enabled');

  await tap(toggle());
  await settle();

  expect(biometrics.prompts).toBe(0);
  expect(store.values.get(PREFERENCE)).toBe('declined');
  expect(toggle()?.props.accessibilityState).toEqual({ checked: false, disabled: false });
  expect(lock.getGate()).toBe('open');
  expect(await restart(store, biometrics, services.session)).toBe('open');
});

it('zapnutí nejdřív ověří; po zapnutí je další start zamčený', async () => {
  const biometrics = phone('faceId');
  const { toggle, store, services } = await open(biometrics, 'declined');
  expect(toggle()?.props.accessibilityState).toEqual({ checked: false, disabled: false });

  await tap(toggle());
  await settle();

  expect(biometrics.prompts).toBe(1);
  expect(store.values.get(PREFERENCE)).toBe('enabled');
  expect(toggle()?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(await restart(store, biometrics, services.session)).toBe('locked');
});

it.each([
  ['failed', 'Ověření se nepovedlo, odemykání zůstává vypnuté.'],
  ['unavailable', 'Telefon teď ověření nezvládne, odemykání zůstává vypnuté. Zkontroluj, že máš zapsaný obličej nebo otisk a nastavený kód telefonu.'],
] as const)('zapnutí s výsledkem %s zůstane vypnuté a řekne proč', async (outcome, message) => {
  const { screen, toggle, store, services } = await open(phone('faceId', outcome), 'declined');

  await tap(toggle());
  await settle();

  expect(textsOf(screen)).toContain(message);
  expect(toggle()?.props.accessibilityState).toEqual({ checked: false, disabled: false });
  expect(store.values.get(PREFERENCE)).toBe('declined');
  expect(await restart(store, phone('faceId'), services.session)).toBe('open');
});

it('během ověření je přepínač vypnutý, takže druhé ťuknutí nic nepošle', async () => {
  let release: (outcome: BiometricOutcome) => void = () => undefined;
  const biometrics: Biometrics & { prompts: number } = {
    prompts: 0,
    availableKind: async () => 'faceId',
    authenticate: () => {
      biometrics.prompts++;

      return new Promise<BiometricOutcome>((resolve) => (release = resolve));
    },
  };
  const { toggle } = await open(biometrics, 'declined');

  await tap(toggle());
  expect(toggle()?.props.accessibilityState).toEqual({ checked: false, disabled: true });
  await tap(toggle());
  expect(biometrics.prompts).toBe(1);

  release('success');
  await settle();
  expect(toggle()?.props.accessibilityState).toEqual({ checked: true, disabled: false });
});

it('na telefonu s otiskem se přepínač jmenuje podle otisku', async () => {
  const { toggle } = await open(phone('fingerprint'), 'enabled');

  expect(toggle()?.props.accessibilityLabel).toBe('Odemykat otiskem');
});
