import type { ApiClient } from '@remeslobot/contracts';
import { requestKey } from '@/api/idempotency/RequestKey';
import { isCode } from '@/api/rejection';
import type { DeviceSigner } from '@/signature/deviceSigner';
import type { DeviceIdentity } from './DeviceIdentity';
import type { PushToken } from './push/PushToken';
import { registerDevice } from './registerDevice';

/**
 * Stav klíče na serveru. `signing_key_exists` = server má k zařízení jiný klíč (např. telefon obnovený
 * ze zálohy); opakování nepomůže, pomůže odhlásit a přihlásit se (TODO(#50) obnova v Zařízeních).
 */
export type SigningKeyState = 'registered' | 'unregistered' | 'signing_key_exists';

/**
 * Registrace zařízení s veřejným podpisovým klíčem (#276) a push tokenem (#304) a její stav v tomhle sezení.
 * `register` zaregistruje vždy (po přihlášení a studeném startu), `ensure` jen když ještě neprošla:
 * volá se před podpisem a po návratu do popředí, takže klíč, který neprošel na slabém signálu nebo
 * vznikl až po nastavení kódu telefonu, se na server dostane dřív, než by podpis skončil
 * `rejected_signature`. Souběžná volání sdílejí jeden požadavek; stav zapíše jen nejnovější pokus
 * (starší, který doběhne po novém přihlášení, už nic nepřepíše). Selhání nic nevyhodí, jen se vrátí
 * jako stav; nic se neopakuje samo (ADR 0043).
 */
export class SigningKeyRegistration {
  private state: SigningKeyState = 'unregistered';
  private running: Promise<SigningKeyState> | null = null;
  private generation = 0;
  /** Push token, který přečetl poslední pokus; `undefined` = žádný ještě neběžel. */
  private readToken: string | null | undefined;

  constructor(
    private readonly api: ApiClient,
    private readonly identity: DeviceIdentity,
    private readonly signer: DeviceSigner,
    private readonly pushToken: PushToken,
    private readonly newUuid: () => string,
  ) {}

  /** Nová registrace (nové sezení): dokud nedoběhne, klíč se nepovažuje za zaregistrovaný. */
  register(): Promise<SigningKeyState> {
    const generation = ++this.generation;
    this.state = 'unregistered';
    const running = this.attempt().then((state) => {
      if (generation === this.generation) {
        this.state = state;
        this.running = null;
      }

      return state;
    });
    this.running = running;

    return running;
  }

  /** Registrace, jen pokud klíč na serveru ještě není. */
  ensure(): Promise<SigningKeyState> {
    if (this.state === 'registered') return Promise.resolve(this.state);

    return this.running ?? this.register();
  }

  /** Návrat do popředí: co neprošlo, zkusí znovu; oznámení mezitím povolená nebo vypnutá v nastavení telefonu zaregistruje. */
  async refresh(): Promise<void> {
    if (this.state !== 'registered') await this.ensure();
    else await this.tokenIs(await this.pushToken.current());
  }

  /**
   * Telefon má token `token`; jiný než ten, který četl poslední pokus, se zaregistruje. Porovnává se přečtený, ne odeslaný:
   * telefon ohlásí token po každém čtení, takže by se neúspěšný pokus opakoval dokola (ADR 0043).
   */
  async tokenIs(token: string | null): Promise<void> {
    await this.running;
    if (token !== this.readToken) await this.register();
  }

  private async attempt(): Promise<SigningKeyState> {
    try {
      const signingKey = await this.signer.publicKey();
      const pushToken = await this.pushToken.current();
      this.readToken = pushToken;
      const { ok, code } = await registerDevice(this.api, this.identity, pushToken, requestKey(this.newUuid), signingKey);
      if (isCode(code, 'signing_key_exists')) return code;
      // Telefon, který podpis neumí vůbec (Android do #1785), klíč nikdy mít nebude: stačí zařízení.

      return ok && (signingKey !== null || !this.signer.supported) ? 'registered' : 'unregistered';
    } catch {
      return 'unregistered';
    }
  }
}
