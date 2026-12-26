import { randomUUID } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';
import { log } from '../../logging/logger.ts';
import type { SpeechUsage } from '../synthesis/speech.ts';

export type ReportSpeech = (company: string, started: number, usage?: SpeechUsage) => Promise<void>;

/** Jeden výkaz za syntézu. I po ztraceném potvrzení musí zůstat stejné ID a den firmy. */
export function speechReporter(apiUrl: string, secret: string, model: string, send = fetch): ReportSpeech {
  if (secret.trim().length < 32) throw new Error('VOICE_SPEND_SECRET musí mít alespoň 32 znaků.');
  const url = new URL('/internal/speech-spend', apiUrl);

  return async (company, started, usage) => {
    const body = JSON.stringify({
      company_id: company, call_id: randomUUID(), occurred_at: started, model,
      input_tokens: usage?.inputTokens ?? 0, output_tokens: usage?.outputTokens ?? 0,
    });
    let status: number | undefined;
    for (const wait of [0, 250, 1000]) {
      if (wait) await delay(wait);
      try {
        const response = await send(url, {
          method: 'POST', redirect: 'error', signal: AbortSignal.timeout(3000),
          headers: { authorization: 'Bearer ' + secret, 'content-type': 'application/json', accept: 'application/json' },
          body,
        });
        status = response.status;
        if (status === 204) return;
        await response.body?.cancel();
        if (status < 500 && status !== 429 && status !== 408) break;
      } catch {
        status = undefined;
      }
    }
    log.error('speech_spend_failed', { status });
  };
}
