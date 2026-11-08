// Stropy veřejné výlohy (#24, review B1). Hodnoty jsou odhad pro pilot, žádné měření za nimi není.
// PHP obsluhuje živý endpoint i formulář a aplikaci, proto má strop hlavně souběh volání Laravelu.

export const STOREFRONT_LIMITS = {
  /** Spojení na jednu relaci výlohy: pár karet téhož prohlížeče. Klíč relace dodá Laravel. */
  connectionsPerSession: 3,
  /** Spojení z jedné adresy: firma nebo rodina za jednou veřejnou adresou. */
  connectionsPerAddress: 20,
  /** Spojení celkem: 300 otevřených v klidu je asi 60 dotazů za sekundu na Laravel. */
  connectionsTotal: 300,
  /** Odmítnuté spojení, které nepotvrdí zavření, se po této době ukončí natvrdo. */
  deniedCloseMs: 1_000,
  /** Souběžných volání Laravelu; musí zůstat pod počtem PHP workerů, aby zbyl formulář. */
  concurrentCalls: 2,
  /** Dotazování během tahu a krátce po připojení. */
  activePollMs: 750,
  /** Dotazování, když se nic neděje. */
  idlePollMs: 5_000,
  /** Jak dlouho po poslední změně se dotazuje rychle (čeká se, až tah začne). */
  activeWindowMs: 60_000,
  /** Spojení bez změny se po této době zavře; prohlížeč se znovu připojí, až se vrátí na stránku. */
  maxIdleMs: 30 * 60_000,
};

export type StorefrontLimits = typeof STOREFRONT_LIMITS;

/**
 * Počítá otevřená spojení. Adresa a celek se berou před voláním Laravelu; relaci gateway z cookie
 * nepozná (Laravel ji při každé odpovědi šifruje znovu), její klíč přijde v první odpovědi.
 */
export class ConnectionCaps {
  private total = 0;
  private readonly sessions = new Map<string, number>();
  private readonly addresses = new Map<string, number>();

  constructor(private readonly limits: StorefrontLimits) {}

  /** Vezme místo pro adresu a v celku a vrátí jeho uvolnění; `null`, když je strop plný. */
  take(address: string): (() => void) | null {
    if (this.total >= this.limits.connectionsTotal || (this.addresses.get(address) ?? 0) >= this.limits.connectionsPerAddress) {
      return null;
    }
    this.total += 1;
    bump(this.addresses, address, 1);

    return once(() => {
      this.total -= 1;
      bump(this.addresses, address, -1);
    });
  }

  /** Vezme místo pro relaci a vrátí jeho uvolnění; `null`, když je strop plný. */
  takeSession(sessionKey: string): (() => void) | null {
    if ((this.sessions.get(sessionKey) ?? 0) >= this.limits.connectionsPerSession) return null;
    bump(this.sessions, sessionKey, 1);

    return once(() => bump(this.sessions, sessionKey, -1));
  }
}

function once(release: () => void): () => void {
  let released = false;

  return () => {
    if (released) return;
    released = true;
    release();
  };
}

function bump(counts: Map<string, number>, key: string, by: number): void {
  const next = (counts.get(key) ?? 0) + by;
  if (next > 0) {
    counts.set(key, next);
  } else {
    counts.delete(key);
  }
}
