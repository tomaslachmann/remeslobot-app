import type { components } from '@remeslobot/contracts';
import type { SecretStore } from '../storage/SecretStore';

export type Platform = components['schemas']['Platform'];
export type DeviceInfo = { id: string; platform: Platform };

const DEVICE_ID_KEY = 'device.id';

/**
 * Identita zařízení: ID vygeneruje aplikace jednou a drží ho v zabezpečeném úložišti, takže
 * po odhlášení a dalším přihlášení je to pořád totéž zařízení (server ho po odhlášení uvolní).
 */
export class DeviceIdentity {
  private cached: string | null = null;

  constructor(
    private readonly store: SecretStore,
    private readonly newId: () => string,
    readonly platform: Platform,
  ) {}

  async current(): Promise<DeviceInfo> {
    this.cached ??= await this.store.get(DEVICE_ID_KEY);
    if (this.cached === null) return this.renew();

    return { id: this.cached, platform: this.platform };
  }

  /** Nové ID, když server hlásí, že zařízení patří jinému uživateli (`device_taken`). */
  async renew(): Promise<DeviceInfo> {
    const id = this.newId();
    await this.store.set(DEVICE_ID_KEY, id);
    this.cached = id;

    return { id, platform: this.platform };
  }
}
