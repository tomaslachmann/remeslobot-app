import { IDEMPOTENCY_HEADER } from './idempotencyMiddleware';

/**
 * Jedna akce uživatele, kterou jde po výpadku sítě zopakovat (ťuknout znovu). Opakování nese
 * stejný klíč, takže když první požadavek na server došel, akce se neprovede dvakrát (ADR 0043).
 * Klíč se obnoví, až server odpoví (jakoukoli odpovědí): další ťuknutí je už nová akce.
 * Nic se samo neopakuje ani nečeká ve frontě; automatické opakování po připojení řeší #112.
 */
export class IdempotentWrite {
  private key: string;

  constructor(private readonly newKey: () => string) {
    this.key = newKey();
  }

  async run<T>(request: (headers: Record<string, string>) => Promise<T>): Promise<T> {
    const result = await request({ [IDEMPOTENCY_HEADER]: this.key });
    this.key = this.newKey();

    return result;
  }
}
