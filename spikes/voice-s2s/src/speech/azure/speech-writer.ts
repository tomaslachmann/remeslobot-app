// Azure TTS pro text, který přichází po kouscích (delty z modelu). Varianty v registru (`?azure=`):
// `sentence` = po větách přes REST (každá věta jeden požadavek), `stream` = input text streaming
// Speech SDK (v2 WebSocket, delty rovnou do syntézy, bez SSML: tempo přes požadavek SDK, ticho výchozí). Zvuk jde v pořadí odpovědí do fronty Vonage.
import { sentenceWriter } from './sentence-writer.ts';
import { streamWriter } from './stream-writer.ts';

/** Jedna odpověď Báry: text po kouscích, konec, nebo zrušení (skákání do řeči). */
export type SpeechWriter = { write(text: string): void; end(): void; cancel(): void };

export type SpeechDeps = {
  enqueue(pcm: Buffer): void;
  log(type: string, data: Record<string, unknown>): void;
  /** Tempo řeči (rate.ts): `sentence` v SSML `<prosody rate>`, `stream` přes SpeechSynthesisRequest.rate. */
  rate: string;
  /** SSML ticha na okrajích věty (silence.ts), prázdné = výchozí; umí ho jen `sentence`. */
  silence: string;
};

/** Hlas pro celý hovor: `begin` otevře zápis jedné odpovědi, `pending` = syntéza ještě běží. */
export type SpeechChannel = { begin(responseId: string): SpeechWriter; readonly pending: boolean; close(): void };

const channels: Record<string, (deps: SpeechDeps) => SpeechChannel> = { sentence: sentenceWriter, stream: streamWriter };

export function speechChannel(name: string | null, deps: SpeechDeps): SpeechChannel {
  const create = channels[name ?? 'sentence'];
  if (create === undefined) throw new Error(`Neznámá syntéza Azure ${name} (${Object.keys(channels).join(', ')})`);
  return create(deps);
}
