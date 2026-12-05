import type { ApiClient } from '@remeslobot/contracts';
import { requestKey } from '@/api/idempotency/RequestKey';
import type { DeviceSigner } from '@/signature/deviceSigner';
import type { DeviceIdentity } from './DeviceIdentity';
import { registerDevice } from './registerDevice';

/**
 * Registrace zařízení s veřejným podpisovým klíčem (#276) a jestli v tomhle sezení prošla.
 * `register` zaregistruje vždy (po přihlášení a studeném startu), `ensure` jen když ještě neprošla:
 * volá se před podpisem a po návratu do popředí, takže klíč, který neprošel na slabém signálu nebo
 * vznikl až po nastavení kódu telefonu, se na server dostane dřív, než by podpis skončil
 * `rejected_signature`. Souběžná volání sdílejí jeden požadavek. Selhání nic nevyhodí, jen vrátí `false`;
 * nic se neopakuje samo (ADR 0043).
 */
export class SigningKeyRegistration {
  private registered = false;
  private running: Promise<boolean> | null = null;

  constructor(
    private readonly api: ApiClient,
    private readonly identity: DeviceIdentity,
    private readonly signer: DeviceSigner,
    private readonly newUuid: () => string,
  ) {}

  /** Nová registrace (nové sezení): dokud nedoběhne, klíč se nepovažuje za zaregistrovaný. */
  register(): Promise<boolean> {
    this.registered = false;
    this.running = this.attempt().finally(() => {
      this.running = null;
    });

    return this.running;
  }

  /** Registrace, jen pokud klíč na serveru ještě není; `true`, když je. */
  ensure(): Promise<boolean> {
    if (this.registered) return Promise.resolve(true);

    return this.running ?? this.register();
  }

  private async attempt(): Promise<boolean> {
    try {
      const signingKey = await this.signer.publicKey();
      // TODO(#75): push token až po vysvětlení v seznámení; do té doby zařízení bez tokenu (#32).
      const ok = await registerDevice(this.api, this.identity, null, requestKey(this.newUuid), signingKey);
      // Telefon, který podpis neumí vůbec (Android do #1785), klíč nikdy mít nebude: stačí zařízení.
      this.registered = ok && (signingKey !== null || !this.signer.supported);

      return this.registered;
    } catch {
      return false;
    }
  }
}
