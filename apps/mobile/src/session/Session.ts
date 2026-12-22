import type { ApiClient, paths } from '@remeslobot/contracts';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { rejected, type Rejected } from '@/api/rejection';
import type { SecretStore } from '@/storage/SecretStore';
import { setCompanyTimeZone } from '@/time/company/companyTimeZone';

export type Me = paths['/me']['get']['responses'][200]['content']['application/json'];

export type SessionState =
  | { status: 'restoring' }
  | { status: 'signedOut' }
  /** Token je uložený, ale `/me` se nepodařilo načíst (bez signálu). Chování bez signálu je v #112. */
  | { status: 'unreachable' }
  | { status: 'signedIn'; me: Me };

const TOKEN_KEY = 'session.token';

/**
 * Přihlášení v telefonu: token v zabezpečeném úložišti, přihlášený uživatel z `/me`.
 * Po restartu aplikace zůstane uživatel přihlášený, dokud server token neodmítne (401).
 */
export class Session {
  private state: SessionState = { status: 'restoring' };
  private currentToken: string | null = null;
  private readonly listeners = new Set<() => void>();

  constructor(
    private readonly store: SecretStore,
    private readonly api: ApiClient,
  ) {}

  getState = (): SessionState => this.state;

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  token(): string | null {
    return this.currentToken;
  }

  async restore(): Promise<void> {
    this.currentToken = await this.store.get(TOKEN_KEY);
    if (this.currentToken === null) return this.set({ status: 'signedOut' });
    await this.refresh();
  }

  async signedIn(token: string): Promise<void> {
    await this.store.set(TOKEN_KEY, token);
    this.currentToken = token;
    await this.refresh();
  }

  /**
   * Znovu načte `/me` (po restartu, po doplnění telefonu, po návratu signálu nebo do popředí). S `quiet` je načtení
   * jen kosmetické doplnění: při výpadku nebo chybě serveru stav zůstane, jak je (401 odhlásí dál).
   */
  async refresh({ quiet = false }: { quiet?: boolean } = {}): Promise<void> {
    const token = this.currentToken;
    if (token === null) return;
    try {
      const { data, response } = await this.api.GET('/me');
      // Odpověď na token, který mezitím skončil (odhlášení, jiný účet), už nic nemění.
      if (token !== this.currentToken) return;
      // 401 vyřídí middleware přes expire().
      if (data !== undefined) this.set({ status: 'signedIn', me: data });
      else if (response.status !== 401 && !quiet) this.set({ status: 'unreachable' });
    } catch {
      if (!quiet && token === this.currentToken) this.set({ status: 'unreachable' });
    }
  }

  /**
   * Odhlášení: server smaže token i zařízení s push tokenem, teprve pak aplikace token zapomene.
   * Bez signálu (vyhodí) nebo při chybě serveru (odmítnutí) uživatel zůstane přihlášený; jinak
   * by server dál posílal oznámení na telefon, který už nikomu nepatří. Moje rozhodnutí
   * (implementace). Token, který server už nezná (401), aplikace zapomene vždy.
   */
  async signOut(key: RequestKey): Promise<{ status: 'signedOut' } | Rejected> {
    const { response } = await this.api.DELETE('/auth/token', { headers: key.headers() });
    if (!response.ok && response.status !== 401) {
      return rejected({ code: null, message: 'Odhlášení se teď nepodařilo. Zkus to znovu.', retryAfter: null });
    }
    await this.forget();

    return { status: 'signedOut' };
  }

  /** Server token odmítl (vypršel po nečinnosti): aplikace ho zapomene. */
  expire(): void {
    void this.forget();
  }

  private async forget(): Promise<void> {
    this.currentToken = null;
    await this.store.delete(TOKEN_KEY);
    this.set({ status: 'signedOut' });
  }

  private set(state: SessionState): void {
    this.state = state;
    // Časy zpráv se ukazují v pásmu firmy, kterou aplikace otevírá (první z `/me`, #686); jinak v pásmu telefonu.
    setCompanyTimeZone(state.status === 'signedIn' ? (state.me.companies[0]?.timezone ?? null) : null);
    this.listeners.forEach((listener) => listener());
  }
}
