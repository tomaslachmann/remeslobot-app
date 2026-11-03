import { requestKey, type RequestKey } from './RequestKey';

/**
 * Jedna akce uživatele, kterou jde po výpadku sítě zopakovat (ťuknout znovu). Opakování nese
 * stejný klíč, takže když první požadavek na server došel, akce se neprovede dvakrát (ADR 0043).
 * Klíč se obnoví, až server odpoví (jakoukoli odpovědí), nebo když uživatel změní vstup
 * (`reset`): další ťuknutí je pak nová akce. Nic se samo neopakuje ani nečeká ve frontě;
 * opakování po připojení řeší #112.
 */
export class IdempotentWrite {
  private readonly key: ReturnType<typeof requestKey>;

  constructor(newKey: () => string) {
    this.key = requestKey(newKey);
  }

  async run<T>(request: (key: RequestKey) => Promise<T>): Promise<T> {
    const result = await request(this.key);
    this.key.reset();

    return result;
  }

  reset(): void {
    this.key.reset();
  }
}
