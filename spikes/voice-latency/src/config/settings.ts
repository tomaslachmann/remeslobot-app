// Nastavení spiku z proměnných prostředí (ne tajných). Výchozí hodnoty odpovídají zadání #18.
import { fileURLToPath } from 'node:url';

const number = (name: string, fallback: number): number => {
  const raw = process.env[name];
  return raw === undefined || raw === '' ? fallback : Number(raw);
};

export const settings = {
  host: process.env.VOICE_HOST ?? '127.0.0.1',
  port: number('VOICE_PORT', 8788),
  /** Výchozí režim odpovědi (`echo` | `model`); přebije ho `?mode=` v answer_url. */
  mode: process.env.VOICE_MODE ?? 'echo',
  /** Výchozí syntéza (`talk` | `socket` | `none`); přebije ji `?speech=` v answer_url. */
  speech: process.env.VOICE_SPEECH ?? 'talk',
  /** Pevná veřejná adresa; prázdné = hlavička Host z požadavku na /answer. */
  publicHost: process.env.VOICE_PUBLIC_HOST ?? '',
  dataDir: process.env.VOICE_DATA_DIR ?? fileURLToPath(new URL('../../data/', import.meta.url)),
  journalName: process.env.VOICE_JOURNAL ?? `calls-${new Date().toISOString().slice(0, 10)}.jsonl`,
  vonageApi: process.env.VONAGE_API_BASE ?? 'https://api.nexmo.com',
  deepgram: {
    model: process.env.VOICE_DG_MODEL ?? 'nova-3',
    language: process.env.VOICE_DG_LANGUAGE ?? 'cs',
    endpointingMs: number('VOICE_DG_ENDPOINTING', 300),
    utteranceEndMs: number('VOICE_DG_UTTERANCE_END', 1000),
    smartFormat: (process.env.VOICE_DG_SMART_FORMAT ?? 'true') === 'true',
  },
  anthropic: {
    model: process.env.VOICE_MODEL ?? 'claude-haiku-5-5',
    // Stejná verze API jako překladač v apps/api (AnthropicTranslator::VERSION).
    version: '2026-10-21',
    maxTokens: number('VOICE_MODEL_MAX_TOKENS', 200),
  },
  greeting: 'Dobrý den, tady Bára, asistentka řemeslníka. Co pro vás můžu udělat?',
} as const;
