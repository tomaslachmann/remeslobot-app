// Stav delegací GPT-Live (client delegation): čeká na Haiku → výsledek odeslán přes commentary.append.
// Podle stavu dostává zvuk Báry značku: `bridge` (čeká se na backend), `content` (GPT-Live potvrdil výsledek backendu,
// do další delegace), `self` (ještě žádná delegace: GPT-Live mluví sám od sebe). Co GPT-Live přidal
// k výsledku navíc, ukáže report srovnáním textu Haiku s přepisem úseku `content`.
export type DelegationState = { id: string; createdAt: number; resultSentAt: number | null; appendedAt: number | null; superseded: boolean };

export class Delegations {
  readonly #all = new Map<string, DelegationState>();
  #latest: DelegationState | null = null;

  created(id: string, at: number): DelegationState {
    if (this.#latest !== null && this.#latest.resultSentAt === null) this.#latest.superseded = true;
    const state: DelegationState = { id, createdAt: at, resultSentAt: null, appendedAt: null, superseded: false };
    this.#all.set(id, state);
    this.#latest = state;
    return state;
  }

  resultSent(id: string, at: number): void {
    const state = this.#all.get(id);
    if (state !== undefined) state.resultSentAt = at;
  }

  /** GPT-Live potvrdil výsledek (session.commentary.appended): odsud zvuk nese obsah. */
  appended(id: string, at: number): void {
    const state = this.#all.get(id);
    if (state !== undefined) state.appendedAt = at;
  }

  isCurrent(id: string): boolean {
    return this.#latest?.id === id && !(this.#all.get(id)?.superseded ?? true);
  }

  label(): string {
    const latest = this.#latest;
    if (latest !== null && latest.appendedAt === null) return 'bridge';
    return latest === null ? 'self' : 'content';
  }
}
