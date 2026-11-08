import { navigationGuards, type NavigationGuards } from '@/session/navigationGuards';
import type { Session } from '@/session/Session';
import type { SecretStore } from '@/storage/SecretStore';

/** Čím se telefon ověřuje; podle toho obrazovky volí texty (`biometricTexts`). */
export type BiometricKind = 'faceId' | 'fingerprint';

/** `unavailable`: biometrika teď nejde použít vůbec, takže aplikaci nesmí zamknout. */
export type BiometricOutcome = 'success' | 'failed' | 'unavailable';

/** Šev k biometrice telefonu; v testech falešná. */
export interface Biometrics {
  /** Co je v telefonu nastavené; `null`, když biometrika chybí nebo v ní nikdo není zapsaný. */
  availableKind(): Promise<BiometricKind | null>;
  authenticate(): Promise<BiometricOutcome>;
}

/**
 * Co má aplikace při otevření ukázat: `checking` pod splash screenem, `offer` nabídku po
 * přihlášení, `locked` odemknutí, `open` běžné části aplikace.
 */
export type BiometricGate = 'checking' | 'open' | 'offer' | 'locked';

export type BiometricRoutes = NavigationGuards & { biometricOffer: boolean; biometricUnlock: boolean };

type Preference = 'enabled' | 'declined';

const PREFERENCE_KEY = 'biometric.unlock';

/**
 * Odemykání biometrikou chrání jen otevření aplikace: token dál leží v zabezpečeném úložišti
 * a čte ho `Session` beze změny (#210). Volba platí pro přihlášení na tomto telefonu, po
 * odhlášení se zapomene. Moje rozhodnutí (implementace): cokoli, co biometriku znemožní
 * (chybí, není zapsaná, nativní chyba, nečitelné úložiště), aplikaci otevře; řemeslník se
 * nikdy nesmí zamknout mimo ni.
 */
export class BiometricLock {
  private loaded = false;
  private preference: Preference | null = null;
  private available: BiometricKind | null = null;
  private unlocked = false;
  private readonly listeners = new Set<() => void>();

  constructor(
    private readonly store: SecretStore,
    private readonly biometrics: Biometrics,
    private readonly session: Pick<Session, 'getState' | 'subscribe'>,
  ) {
    session.subscribe(this.sessionChanged);
  }

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  getGate = (): BiometricGate => {
    const state = this.session.getState();
    if (state.status === 'signedOut') return 'open';
    if (state.status === 'restoring' || !this.loaded) return 'checking';
    if (this.available === null || this.unlocked) return 'open';
    if (this.preference === 'enabled') return 'locked';

    return this.preference === null && navigationGuards(state).ready ? 'offer' : 'open';
  };

  /** Texty obrazovek: co telefon používá. Bez biometriky se obrazovky neukazují. */
  kind(): BiometricKind {
    return this.available ?? 'fingerprint';
  }

  /** Načte volbu a schopnosti telefonu při startu. Nikdy nevyhodí. */
  async prepare(): Promise<void> {
    const [preference, available] = await Promise.all([this.readPreference(), this.detectKind()]);
    // Odhlášení (i 401 z obnovy) mohlo volbu mezitím smazat; přečtená hodnota je pak stará.
    this.preference = this.session.getState().status === 'signedOut' ? null : preference;
    this.available = available;
    this.loaded = true;
    this.notify();
  }

  /** „Zapnout“ v nabídce. Odmítnutí nebo neúspěch jen nechá přihlášení bez biometriky. */
  async enable(): Promise<void> {
    const outcome = await this.authenticate();
    this.unlocked = outcome === 'success';
    await this.remember(outcome === 'success' ? 'enabled' : 'declined');
  }

  /** „Teď ne“ v nabídce. */
  decline(): Promise<void> {
    return this.remember('declined');
  }

  /** Neúspěch nechá obrazovku odemknutí; když biometrika přestala být dostupná, aplikace se otevře. */
  async unlock(): Promise<void> {
    if ((await this.authenticate()) === 'failed') return;
    this.unlocked = true;
    this.notify();
  }

  private readonly sessionChanged = () => {
    if (this.session.getState().status === 'signedOut') this.forget();
    this.notify();
  };

  private forget(): void {
    this.preference = null;
    this.unlocked = false;
    this.store.delete(PREFERENCE_KEY).catch(() => undefined);
  }

  private async remember(preference: Preference): Promise<void> {
    this.preference = preference;
    this.notify();
    await this.store.set(PREFERENCE_KEY, preference).catch(() => undefined);
  }

  private async readPreference(): Promise<Preference | null> {
    const stored = await this.store.get(PREFERENCE_KEY).catch(() => null);

    return stored === 'enabled' || stored === 'declined' ? stored : null;
  }

  private detectKind(): Promise<BiometricKind | null> {
    return this.biometrics.availableKind().catch(() => null);
  }

  private authenticate(): Promise<BiometricOutcome> {
    return this.biometrics.authenticate().catch((): BiometricOutcome => 'unavailable');
  }

  private notify(): void {
    this.listeners.forEach((listener) => listener());
  }
}

const closedRoutes: BiometricRoutes = { signedOut: false, unreachable: false, missingPhone: false, ready: false, biometricOffer: false, biometricUnlock: false };

/** Pod splash screenem zůstává `(auth)` jako při obnově sezení: skupina bez dat a bez registrace zařízení. */
const gatedRoutes: Record<Exclude<BiometricGate, 'open'>, BiometricRoutes> = {
  checking: { ...closedRoutes, signedOut: true },
  offer: { ...closedRoutes, biometricOffer: true },
  locked: { ...closedRoutes, biometricUnlock: true },
};

/** Zavřená brána schová všechny části aplikace; otevřená nechá trasy podle stavu přihlášení. */
export function biometricRoutes(guards: NavigationGuards, gate: BiometricGate): BiometricRoutes {
  return gate === 'open' ? { ...closedRoutes, ...guards } : gatedRoutes[gate];
}
