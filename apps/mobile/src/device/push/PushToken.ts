import type { SecretStore } from '@/storage/SecretStore';

/** Oznámení v telefonu: nativní token (APNs, FCM) a zpráva o něm. */
export type PhonePush = {
  /** Token telefonu; `null` bez povolených oznámení. Člověka se neptá. Když ho telefon nedá, vyhodí. */
  readonly token: () => Promise<string | null>;
  /** Volá `listener` po každém získání tokenu, i když ho systém vymění za běhu; vrátí odhlášení odběru. */
  readonly onToken: (listener: (token: string) => void) => () => void;
};

const LAST_TOKEN_KEY = 'device.push_token';

/** Jak dlouho registrace zařízení čeká na token: iOS bez spojení s APNs neodpoví vůbec a čeká na ni i první podpis. */
const WAIT_MS = 5_000;

/**
 * Push token pro registraci zařízení (#304). Registrace token na serveru vždy přepíše, proto když ho povolený
 * telefon zrovna nedá (výpadek APNs nebo FCM), vrátí poslední známý, ať výpadek platný token na serveru nesmaže.
 * Token, který přijde později, ohlásí `onToken`.
 */
export class PushToken {
  constructor(
    private readonly phone: PhonePush,
    private readonly store: SecretStore,
    private readonly waitMs = WAIT_MS,
  ) {}

  async current(): Promise<string | null> {
    let token: string | null;
    try {
      token = await this.inTime(this.phone.token());
    } catch {
      return this.store.get(LAST_TOKEN_KEY);
    }
    // Vypnutá oznámení starý token zapomenou, ať ho pozdější chyba čtení nevrátí.
    await (token === null ? this.store.delete(LAST_TOKEN_KEY) : this.store.set(LAST_TOKEN_KEY, token));

    return token;
  }

  onToken(listener: (token: string) => void): () => void {
    return this.phone.onToken(listener);
  }

  private inTime<T>(work: Promise<T>): Promise<T> {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const late = new Promise<never>((_resolve, reject) => {
      timer = setTimeout(() => reject(new Error('Telefon push token včas nedal.')), this.waitMs);
    });

    return Promise.race([work, late]).finally(() => clearTimeout(timer));
  }
}
