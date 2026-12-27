import type { Middleware, paths } from '@remeslobot/contracts';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { isOnline, untilOnline } from '@/connectivity/onlineSignal';

/** Kolik pokusů má jeden zápis i s tím prvním; stejně jako odpověď z oznámení (ADR 0043). */
export const MAX_WRITE_ATTEMPTS = 3;

/**
 * Jak dlouho po odeslání smí ještě začít opakování. Dost na výtah nebo sklep, ale pokyn starý
 * několik minut se už provést nemá. 30 s si může vzít časový strop prvního pokusu, zbylých 30 s
 * je stejná mez jako u odpovědi z oznámení (ADR 0043).
 */
export const RETRY_WINDOW_MS = 60_000;

/** Prodleva před dalším pokusem: telefon výpadek často ohlásí až po spadlém požadavku. */
export const SIGNAL_SETTLE_MS = 2_000;

/** Zpráva a fotka Báře: klíčem idempotence je na serveru ID záznamu z telefonu v adrese, hlavičku neberou. */
const WRITES_KEYED_BY_ENTRY_ID: ReadonlySet<string> = new Set(['/companies/{company}/conversation/messages/{entry}', '/companies/{company}/conversation/files/{entry}'] satisfies (keyof paths)[]);

/** Je signál zpátky včas? Rozhodují hodiny: v pozadí aplikace časovače stojí a signál může přijít až po hodině. */
async function signalReturned(giveUpAt: number): Promise<boolean> {
  await new Promise((resolve) => setTimeout(resolve, SIGNAL_SETTLE_MS));

  return (await untilOnline(giveUpAt - Date.now())) && Date.now() < giveUpAt;
}

async function sendUntilAnswered(send: () => Promise<Response>, abandoned: () => boolean): Promise<Response> {
  const giveUpAt = Date.now() + RETRY_WINDOW_MS;
  for (let attempt = 1; ; attempt++) {
    try {
      return await send();
    } catch (interruption) {
      if (attempt === MAX_WRITE_ATTEMPTS || !(await signalReturned(giveUpAt)) || abandoned()) throw interruption;
    }
  }
}

/**
 * Jediné místo, kde se opakuje zápis přerušený výpadkem (#112, ADR 0043). Opakuje se jen to, kde
 * server drží klíč: ten v `params.header` smí podle kontraktu poslat jen cesta, která ho bere,
 * a zpráva nebo fotka Báře s ID záznamu. Požadavek nese tytéž hlavičky i tělo, takže server akci neprovede
 * dvakrát. Spadlý znamená síťovou chybu nebo časový strop; každá odpověď serveru je konečná.
 * Co začalo bez signálu, se neopakuje. Nic se neukládá: čeká jen rozběhnutý požadavek v paměti,
 * volající vidí dál běžící odesílání a po posledním neúspěchu původní chybu. Po odhlášení
 * nebo změně účtu se nepokračuje.
 */
export function interruptedWriteRetry(currentToken: () => string | null): {
  marker: Middleware;
  around: (fetch: typeof globalThis.fetch) => typeof globalThis.fetch;
} {
  const retriable = new WeakSet<Request>();

  return {
    marker: {
      onRequest({ request, schemaPath, params }) {
        if (params.header?.[IDEMPOTENCY_HEADER] !== undefined || WRITES_KEYED_BY_ENTRY_ID.has(schemaPath)) retriable.add(request);

        return undefined;
      },
    },
    around: (fetch) => (input, init) => {
      if (!(input instanceof Request) || !retriable.has(input) || !isOnline()) return fetch(input, init);
      const token = currentToken();

      return sendUntilAnswered(() => fetch(input.clone(), init), () => (init?.signal ?? input.signal).aborted || currentToken() !== token);
    },
  };
}
