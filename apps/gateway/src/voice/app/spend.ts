import { randomUUID } from 'node:crypto';
import { log } from '../../logging/logger.ts';
import { postWithRetries } from '../http/post.ts';
import type { SpeechUsage } from '../synthesis/speech.ts';

/**
 * Výkaz jednoho čtení do společné útraty firmy (#2446); nikdy nevyhodí. `started` je začátek syntézy
 * v unixových sekundách, `audioMs` délka zvuku přijatého od poskytovatele. Přerušené čtení spotřebu mít
 * nemusí, cenu pak API odhadne z délky.
 */
export type ReportSpeech = (company: string, started: number, audioMs: number, usage?: SpeechUsage) => Promise<void>;

/**
 * Jeden výkaz za syntézu. I po ztraceném potvrzení musí zůstat stejné ID a den firmy.
 * Výkaz žije jen v paměti: konec procesu nebo výpadek API delší než všechny pokusy ho ztratí,
 * po výpadku zůstane jen `speech_spend_failed` v logu.
 */
export function speechReporter(apiUrl: string, secret: string, model: string, send = fetch): ReportSpeech {
  if (secret.trim().length < 32) throw new Error('VOICE_SPEND_SECRET musí mít alespoň 32 znaků.');
  const url = new URL('/internal/speech-spend', apiUrl);

  return async (company, started, audioMs, usage) => {
    const body = JSON.stringify({
      company_id: company, call_id: randomUUID(), occurred_at: started, model,
      input_tokens: usage?.inputTokens ?? 0, output_tokens: usage?.outputTokens ?? 0, audio_ms: audioMs,
    });
    const headers = { authorization: 'Bearer ' + secret };
    const response = await postWithRetries(url, body, () => headers, { attemptMs: 3000, waitsMs: [0, 250, 1000] }, discard, send);
    if (response?.status === 204) return;
    log.error('speech_spend_failed', { status: response?.status });
  };
}

/** Rozhoduje jen stav, na tělo se nečeká. */
async function discard(response: Response): Promise<string> {
  await response.body?.cancel();

  return '';
}
