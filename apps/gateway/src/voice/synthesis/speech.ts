/** Spotřeba jednoho úseku, jak ji ohlásil poskytovatel. */
export type SpeechUsage = { inputTokens: number; outputTokens: number };

/** Jeden úsek řeči. Telefon (#1011) i aplikace si volí hlas a frekvenci, kterou poskytovatel umí. */
export type SpeechRequest = {
  text: string;
  voice: string;
  language: string;
  sampleRate: number;
  signal: AbortSignal;
  /** Poslední ohlášená spotřeba platí; přerušená syntéza ji nemusí ohlásit vůbec. */
  observe: (usage: SpeechUsage) => void;
};

/** Výstup je mono PCM16 little endian bez hlavičky. Konec úseku je konec proudu, zrušení je signál. */
export type SpeechSynthesizer = {
  (request: SpeechRequest): AsyncIterable<Buffer>;
  warmup?: (signal: AbortSignal) => Promise<void>;
};

/** Selhání poskytovatele: co selhalo a s jakým stavem HTTP. Text odpovědi ani tělo chyby nenese. */
export class SpeechFailed extends Error {
  constructor(readonly event: 'speech_token_failed' | 'speech_failed', readonly status?: number | undefined) {
    super(event);
  }
}
