import { setTimeout as delay } from 'node:timers/promises';

/** Limit platí pro jeden pokus; pokusů je tolik, kolik je čekání před nimi. */
export type RetryLimit = { attemptMs: number; waitsMs: readonly number[] };

/**
 * POST s JSON do Laravelu; nikdy nevyhodí. Opakuje jen chybu sítě, vypršený limit a 5xx, vždy se stejným
 * tělem, tedy i klíčem idempotence. Hlavičky skládá každý pokus znovu, protože podpis nese čas odeslání.
 * Tělo odpovědi pod 500 přečte `read` ještě v limitu pokusu; když vyhodí, je to chyba sítě.
 * Vrátí odpověď posledního pokusu; `undefined`, když na něj žádná nepřišla.
 */
export async function postWithRetries(
  url: URL, body: string, headers: () => Record<string, string>, limit: RetryLimit,
  read: (response: Response) => Promise<string>, send = fetch,
): Promise<{ status: number; text: string } | undefined> {
  let answer: { status: number; text: string } | undefined;
  for (const wait of limit.waitsMs) {
    if (wait) await delay(wait);
    try {
      const response = await send(url, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(limit.attemptMs),
        headers: { ...headers(), 'content-type': 'application/json', accept: 'application/json' },
        body,
      });
      if (response.status < 500) return { status: response.status, text: await read(response) };
      await response.body?.cancel();
      answer = { status: response.status, text: '' };
    } catch {
      answer = undefined;
    }
  }

  return answer;
}
