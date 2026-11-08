// Stropy veřejné výlohy (#24, review B1). Hodnoty jsou odhad pro pilot, žádné měření za nimi není.
// PHP obsluhuje živý endpoint i formulář a aplikaci, proto má strop hlavně souběh volání Laravelu.

export const STOREFRONT_LIMITS = {
  /** Spojení na jednu relaci výlohy: pár karet téhož prohlížeče. */
  connectionsPerSession: 3,
  /** Spojení z jedné adresy: firma nebo rodina za jednou veřejnou adresou. */
  connectionsPerAddress: 20,
  /** Spojení celkem: 300 otevřených v klidu je asi 60 dotazů za sekundu na Laravel. */
  connectionsTotal: 300,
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

/** Počítá otevřená spojení podle relace a adresy. Místo se bere před voláním Laravelu. */
export class ConnectionCaps {
  private total = 0;
  private readonly sessions = new Map<string, number>();
  private readonly addresses = new Map<string, number>();

  constructor(private readonly limits: StorefrontLimits) {}

  /** Vezme místo pro spojení a vrátí jeho uvolnění; `null`, když je některý strop plný. */
  take(session: string, address: string): (() => void) | null {
    if (
      this.total >= this.limits.connectionsTotal
      || (this.sessions.get(session) ?? 0) >= this.limits.connectionsPerSession
      || (this.addresses.get(address) ?? 0) >= this.limits.connectionsPerAddress
    ) {
      return null;
    }
    this.total += 1;
    bump(this.sessions, session, 1);
    bump(this.addresses, address, 1);

    let released = false;

    return () => {
      if (released) return;
      released = true;
      this.total -= 1;
      bump(this.sessions, session, -1);
      bump(this.addresses, address, -1);
    };
  }
}

function bump(counts: Map<string, number>, key: string, by: number): void {
  const next = (counts.get(key) ?? 0) + by;
  if (next > 0) {
    counts.set(key, next);
  } else {
    counts.delete(key);
  }
}
