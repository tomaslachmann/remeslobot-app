import { setTimeout as delay } from 'node:timers/promises';

/** Limit platí pro jeden pokus; pokusů je tolik, kolik je čekání před nimi. */
export type RetryLimit = { attemptMs: number; waitsMs: readonly number[] };

/**
 * POST s JSON do Laravelu; nikdy nevyhodí. Opakuje jen chybu sítě, vypršený limit a 5xx, vždy se stejným
 * tělem, tedy i klíčem idempotence. Hlavičky skládá každý pokus znovu, protože podpis nese čas odeslání.
 * Vrátí odpověď posledního pokusu; `undefined`, když na něj žádná nepřišla.
 */
export async function postWithRetries(
  url: URL, body: string, headers: () => Record<string, string>, limit: RetryLimit, send = fetch,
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
      answer = { status: response.status, text: await response.text() };
      if (answer.status < 500) return answer;
    } catch {
      answer = undefined;
    }
  }

  return answer;
}
