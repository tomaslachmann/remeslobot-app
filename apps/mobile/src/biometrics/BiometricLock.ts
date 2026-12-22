import type { ConfirmationMethod } from './biometricTexts';
import { navigationGuards } from '@/session/navigationGuards';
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

type Preference = 'enabled' | 'declined';

/** Přepínač v Účtu (#1632): `unavailable` = telefon biometriku nemá (nebo ještě není načtená), přepínač se neukáže. */
export type BiometricSetting = 'unavailable' | 'on' | 'off';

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

  /** Jestli se aplikace při otevření odemyká biometrikou; pro přepínač v Účtu (#1632). */
  getSetting = (): BiometricSetting => (!this.loaded || this.available === null ? 'unavailable' : this.preference === 'enabled' ? 'on' : 'off');

  /** Texty obrazovek: co telefon používá. Bez biometriky se obrazovky neukazují. */
  kind(): BiometricKind {
    return this.available ?? 'fingerprint';
  }

  /** Čím se potvrzuje schválení nebo odhlášení zařízení (texty `confirmationTexts`). */
  confirmationMethod = (): ConfirmationMethod => this.available ?? 'passcode';

  /** Načte volbu a schopnosti telefonu při startu. Nikdy nevyhodí. */
  async prepare(): Promise<void> {
    const [preference, available] = await Promise.all([this.readPreference(), this.detectKind()]);
    // Odhlášení (i 401 z obnovy) mohlo volbu mezitím smazat; přečtená hodnota je pak stará.
    this.preference = this.session.getState().status === 'signedOut' ? null : preference;
    this.available = available;
    this.loaded = true;
    this.notify();
  }

  /**
   * „Zapnout“ v nabídce a v Účtu. Odmítnutí nebo neúspěch jen nechá přihlášení bez biometriky. Vrací,
   * jak ověření dopadlo, ať Účet ví, jestli se přepínač zapnul.
   */
  async enable(): Promise<BiometricOutcome> {
    const outcome = await this.authenticate();
    this.unlocked = outcome === 'success';
    await this.remember(outcome === 'success' ? 'enabled' : 'declined');

    return outcome;
  }

  /** Vypnutí v Účtu (#1632): další start aplikace se otevře bez ověření. Aplikace je právě odemčená, takže nic nezamyká. */
  disable(): Promise<void> {
    return this.remember('declined');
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
