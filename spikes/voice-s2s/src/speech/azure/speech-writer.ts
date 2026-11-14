import { sentenceWriter } from './sentence-writer.ts';
import { streamWriter } from './stream-writer.ts';

export type SpeechWriter = { write(text: string): void; end(): void; cancel(): void };

export type SpeechDeps = {
  enqueue(pcm: Buffer, responseId?: string, segmentId?: number): void;
  segmentEnd?(responseId: string, segmentId: number): void;
  log(type: string, data: Record<string, unknown>): void;
  rate: string;
  silence: string;
};

export type SpeechChannel = {
  begin(responseId: string): SpeechWriter;
  readonly pending: boolean;
  /** Optional per-response pending, for precise repair-stop selection. */
  pendingFor?(responseId: string): boolean;
  /** Pevná věta z kódu: zvuk z cache (první použití ho syntetizuje), v pořadí s ostatní řečí. */
  phrase?(text: string, responseId: string): void;
  /** Předsyntetizuje pevné věty do cache, ať pak zazní bez čekání. */
  warm?(texts: readonly string[]): void;
  close(): void;
};

const channels: Record<string, (deps: SpeechDeps) => SpeechChannel> = {
  sentence: sentenceWriter,
  stream: streamWriter,
};

export function speechChannel(name: string | null, deps: SpeechDeps): SpeechChannel {
  const create = channels[name ?? 'sentence'];
  if (create === undefined) throw new Error(`Neznámá syntéza Azure ${name} (${Object.keys(channels).join(', ')})`);
  return create(deps);
}
