import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act } from 'react';
import { fakeServer, me, memoryStore } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { navigationGuards } from '@/session/navigationGuards';
import { Session, type SessionState } from '@/session/Session';
import { requestKey } from '@/api/idempotency/RequestKey';
import { BiometricLock, type BiometricGate, type BiometricOutcome, type Biometrics } from './BiometricLock';
import { biometricRoutes } from './biometricRoutes';
import { BiometricOfferScreen } from './offer/BiometricOfferScreen';
import { BiometricUnlockScreen } from './unlock/BiometricUnlockScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

const TOKEN = 'session.token';
const PREFERENCE = 'biometric.unlock';

function fakeBiometrics(kind: 'faceId' | 'fingerprint' | null = 'faceId', outcome: BiometricOutcome = 'success') {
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

type Handler = Parameters<typeof fakeServer>[0];

async function opened(biometrics: Biometrics, stored: Record<string, string> = { [TOKEN]: 't-1' }, handler: Handler = () => ({ status: 200, body: me })) {
  const server = fakeServer(handler);
  server.setToken(null);
  const store = memoryStore(stored);
  const session = new Session(store, server.api);
  const lock = new BiometricLock(store, biometrics, session);
  await Promise.all([session.restore(), lock.prepare()]);

  return { server, store, session, lock };
}

describe('nabídka po přihlášení', () => {
  it('po prvním přihlášení nabídne biometriku; zapnutí ji ověří a token nechá v úložišti', async () => {
    const biometrics = fakeBiometrics();
    const { store, lock } = await opened(biometrics);
    expect(lock.getGate()).toBe('offer');

    await lock.enable();

    expect(biometrics.prompts).toBe(1);
    expect(lock.getGate()).toBe('open');
    expect(store.values.get(PREFERENCE)).toBe('enabled');
    expect(store.values.get(TOKEN)).toBe('t-1');
  });

  it('„Teď ne“ pustí dál bez ověření a po restartu se nabídka neopakuje', async () => {
    const biometrics = fakeBiometrics();
    const { store, lock } = await opened(biometrics);

    await lock.decline();

    expect(biometrics.prompts).toBe(0);
    expect(lock.getGate()).toBe('open');
    const restarted = await opened(biometrics, Object.fromEntries(store.values));
    expect(restarted.lock.getGate()).toBe('open');
  });

  it.each<BiometricOutcome>(['failed', 'unavailable'])('výsledek %s při zapnutí nezablokuje přihlášení a nic nezapne', async (outcome) => {
    const { store, lock } = await opened(fakeBiometrics('faceId', outcome));

    await lock.enable();

    expect(lock.getGate()).toBe('open');
    expect(store.values.get(PREFERENCE)).toBe('declined');
  });

  it('nativní chyba při zapnutí nezablokuje přihlášení', async () => {
    const biometrics: Biometrics = { availableKind: async () => 'faceId', authenticate: () => Promise.reject(new Error('native')) };
    const { lock } = await opened(biometrics);

    await lock.enable();

    expect(lock.getGate()).toBe('open');
  });

  it('telefon bez biometriky nabídku nedostane', async () => {
    const { lock } = await opened(fakeBiometrics(null));

    expect(lock.getGate()).toBe('open');
  });

  it('nabídka přijde až po doplnění telefonu', async () => {
    let missing = ['phone'];
    const { session, lock } = await opened(fakeBiometrics(), undefined, () => ({ status: 200, body: { ...me, missing } }));
    expect(lock.getGate()).toBe('open');

    missing = [];
    await session.refresh();

    expect(lock.getGate()).toBe('offer');
  });

  it('bez signálu se nenabízí, aplikace ukáže obrazovku nedostupnosti', async () => {
    const { session, lock } = await opened(fakeBiometrics(), undefined, () => 'network');

    expect(session.getState().status).toBe('unreachable');
    expect(lock.getGate()).toBe('open');
  });

  it('nenapsatelné úložiště přihlášení nezablokuje', async () => {
    const biometrics = fakeBiometrics();
    const { store, lock } = await opened(biometrics);
    store.set = () => Promise.reject(new Error('keychain'));

    await lock.enable();

    expect(lock.getGate()).toBe('open');
  });
});

describe('otevření aplikace se zapnutou biometrikou', () => {
  const enabled = { [TOKEN]: 't-1', [PREFERENCE]: 'enabled' };

  it('aplikaci zamkne a úspěšné ověření ji otevře', async () => {
    const { lock } = await opened(fakeBiometrics(), enabled);
    expect(lock.getGate()).toBe('locked');

    await lock.unlock();

    expect(lock.getGate()).toBe('open');
  });

  it('neúspěšné ověření nechá zamčeno a jde zkusit znovu', async () => {
    const biometrics = fakeBiometrics('faceId', 'failed');
    const { lock } = await opened(biometrics, enabled);

    await lock.unlock();
    expect(lock.getGate()).toBe('locked');

    biometrics.outcome = 'success';
    await lock.unlock();
    expect(lock.getGate()).toBe('open');
  });

  it('biometrika, která přestala být dostupná při ověření, aplikaci otevře', async () => {
    const { lock } = await opened(fakeBiometrics('faceId', 'unavailable'), enabled);

    await lock.unlock();

    expect(lock.getGate()).toBe('open');
  });

  it('nativní chyba při odemykání aplikaci otevře', async () => {
    const biometrics: Biometrics = { availableKind: async () => 'faceId', authenticate: () => Promise.reject(new Error('native')) };
    const { lock } = await opened(biometrics, enabled);

    await lock.unlock();

    expect(lock.getGate()).toBe('open');
  });

  it('telefon, kde biometrika mezitím zmizela, aplikaci otevře bez ověření', async () => {
    const { lock } = await opened(fakeBiometrics(null), enabled);

    expect(lock.getGate()).toBe('open');
  });

  it('nečitelné schopnosti telefonu aplikaci otevřou', async () => {
    const biometrics: Biometrics = { availableKind: () => Promise.reject(new Error('native')), authenticate: async () => 'success' };
    const { lock } = await opened(biometrics, enabled);

    expect(lock.getGate()).toBe('open');
  });

  it('nečitelná volba aplikaci nezamkne, jen se znovu nabídne', async () => {
    const store = memoryStore(enabled);
    const get = store.get.bind(store);
    store.get = (key) => (key === PREFERENCE ? Promise.reject(new Error('keychain')) : get(key));
    const server = fakeServer(() => ({ status: 200, body: me }));
    const session = new Session(store, server.api);
    const lock = new BiometricLock(store, fakeBiometrics(), session);
    await Promise.all([session.restore(), lock.prepare()]);

    expect(lock.getGate()).toBe('offer');
  });

  it('zamkne i bez signálu', async () => {
    const { lock } = await opened(fakeBiometrics(), enabled, () => 'network');

    expect(lock.getGate()).toBe('locked');
  });

  it('dokud není volba načtená, nic se neotevře', async () => {
    const server = fakeServer(() => ({ status: 200, body: me }));
    const store = memoryStore(enabled);
    const session = new Session(store, server.api);
    const lock = new BiometricLock(store, fakeBiometrics(), session);
    await session.restore();

    expect(lock.getGate()).toBe('checking');
  });

  it('odemknout, odhlásit a přihlásit znovu: další přihlášení dostane nabídku, ne otevřenou aplikaci', async () => {
    const { store, session, lock } = await opened(fakeBiometrics(), enabled, (r) => (r.method === 'DELETE' ? { status: 204 } : { status: 200, body: me }));
    await lock.unlock();
    expect(lock.getGate()).toBe('open');

    await session.signOut(requestKey(() => 'tap-1'));
    expect(store.values.has(PREFERENCE)).toBe(false);
    await session.signedIn('t-2');

    expect(lock.getGate()).toBe('offer');
  });

  it('odhlášení během načítání nenechá starou volbu: další přihlášení nezamkne', async () => {
    let finishDetection: (kind: 'faceId') => void = () => undefined;
    const biometrics: Biometrics = {
      availableKind: () => new Promise((resolve) => (finishDetection = resolve)),
      authenticate: async () => 'success',
    };
    const server = fakeServer(() => ({ status: 200, body: me }));
    const store = memoryStore(enabled);
    const session = new Session(store, server.api);
    const lock = new BiometricLock(store, biometrics, session);
    const preparing = lock.prepare();
    await session.restore();

    session.expire();
    await act(async () => undefined);
    finishDetection('faceId');
    await preparing;

    expect(store.values.has(PREFERENCE)).toBe(false);
    await session.signedIn('t-2');
    expect(lock.getGate()).toBe('offer');
  });
});

describe('obrazovky', () => {
  beforeEach(resetNativeSystem);

  function servicesWith(opening: Awaited<ReturnType<typeof opened>>) {
    const { services } = fakeServices(() => ({ status: 204 }));
    provideServices({ ...services, session: opening.session, api: opening.server.api, biometricLock: opening.lock });
  }

  it('nabídka ukáže texty podle Face ID a ťuknutí na Zapnout ověří', async () => {
    const biometrics = fakeBiometrics();
    const opening = await opened(biometrics);
    servicesWith(opening);
    const screen = await renderNative(<BiometricOfferScreen />);

    expect(textsOf(screen)).toContain('Příště se přihlásíš obličejem?');
    expect(textsOf(screen)).toContain('Nebudeš čekat na SMS, ani v rukavicích na stavbě.');
    expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(['scanSmileyLine']);
    await tap(buttonNamed(screen, 'Zapnout Face ID'));

    expect(biometrics.prompts).toBe(1);
    expect(opening.lock.getGate()).toBe('open');
  });

  it('nabídka na telefonu s otiskem mluví o otisku a Teď ne neověřuje', async () => {
    const biometrics = fakeBiometrics('fingerprint');
    const opening = await opened(biometrics);
    servicesWith(opening);
    const screen = await renderNative(<BiometricOfferScreen />);

    expect(textsOf(screen)).toContain('Příště se přihlásíš otiskem?');
    expect(textsOf(screen)).toContain('Nebudeš čekat na SMS.');
    expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(['fingerprintLine']);
    await tap(buttonNamed(screen, 'Teď ne'));

    expect(biometrics.prompts).toBe(0);
    expect(opening.store.values.get(PREFERENCE)).toBe('declined');
  });

  it('odemknutí se spustí ťuknutím a po úspěchu otevře aplikaci', async () => {
    const biometrics = fakeBiometrics();
    const opening = await opened(biometrics, { [TOKEN]: 't-1', [PREFERENCE]: 'enabled' });
    servicesWith(opening);
    const screen = await renderNative(<BiometricUnlockScreen />);

    expect(biometrics.prompts).toBe(0);
    await tap(buttonNamed(screen, 'Přihlásit obličejem'));

    expect(biometrics.prompts).toBe(1);
    expect(opening.lock.getGate()).toBe('open');
  });

  it('odemknutí na telefonu s otiskem mluví o otisku a ukáže ikonu otisku', async () => {
    const biometrics = fakeBiometrics('fingerprint');
    const opening = await opened(biometrics, { [TOKEN]: 't-1', [PREFERENCE]: 'enabled' });
    servicesWith(opening);
    const screen = await renderNative(<BiometricUnlockScreen />);

    expect(buttonNamed(screen, 'Přihlásit otiskem')).toBeDefined();
    expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(['fingerprintLine']);
  });

  it('Použít telefonní číslo odhlásí na serveru, zapomene token i volbu a vrátí přihlášení', async () => {
    const biometrics = fakeBiometrics('faceId', 'failed');
    const opening = await opened(biometrics, { [TOKEN]: 't-1', [PREFERENCE]: 'enabled' }, (r) => (r.method === 'DELETE' ? { status: 204 } : { status: 200, body: me }));
    servicesWith(opening);
    const screen = await renderNative(<BiometricUnlockScreen />);

    await tap(buttonNamed(screen, 'Použít telefonní číslo'));
    await act(async () => undefined);

    expect(opening.server.requests.at(-1)?.path).toBe('/auth/token');
    expect(opening.store.values.has(TOKEN)).toBe(false);
    expect(opening.store.values.has(PREFERENCE)).toBe(false);
    expect(opening.session.getState()).toEqual({ status: 'signedOut' });
    expect(opening.lock.getGate()).toBe('open');
    expect(biometrics.prompts).toBe(0);
  });

  it('bez signálu zůstane zamčeno, řekne proč a odemknout jde dál', async () => {
    const biometrics = fakeBiometrics();
    const opening = await opened(biometrics, { [TOKEN]: 't-1', [PREFERENCE]: 'enabled' }, (r) => (r.method === 'DELETE' ? 'network' : { status: 200, body: me }));
    servicesWith(opening);
    const screen = await renderNative(<BiometricUnlockScreen />);

    await tap(buttonNamed(screen, 'Použít telefonní číslo'));
    await act(async () => undefined);

    expect(nativeSystem.announcements).toHaveLength(1);
    expect(opening.store.values.get(TOKEN)).toBe('t-1');
    expect(opening.lock.getGate()).toBe('locked');
    await tap(buttonNamed(screen, 'Přihlásit obličejem'));
    expect(opening.lock.getGate()).toBe('open');
  });
});

describe('trasy', () => {
  const ready: SessionState = { status: 'signedIn', me };
  const missingPhone: SessionState = { status: 'signedIn', me: { ...me, missing: ['phone'] } };

  it.each<[SessionState, BiometricGate, keyof ReturnType<typeof biometricRoutes>]>([
    [ready, 'locked', 'biometricUnlock'],
    [{ status: 'unreachable' }, 'locked', 'biometricUnlock'],
    [ready, 'offer', 'biometricOffer'],
    [ready, 'checking', 'signedOut'],
    [ready, 'open', 'ready'],
    [{ status: 'signedOut' }, 'open', 'signedOut'],
    [{ status: 'unreachable' }, 'open', 'unreachable'],
    [missingPhone, 'open', 'missingPhone'],
  ])('stav %o s bránou %s otevře právě jednu část aplikace', (state, gate, route) => {
    const routes = biometricRoutes(navigationGuards(state), gate);

    expect(Object.entries(routes).filter(([, open]) => open).map(([name]) => name)).toEqual([route]);
  });
});
