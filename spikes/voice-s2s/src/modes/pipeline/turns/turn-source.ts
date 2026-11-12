// Odkud pipeline bere tahy volajícího (`?stt=`): `gpt-transcribe` (Realtime transcription session se server
// VAD) nebo `mai` (MAI-Transcribe-2-Streaming: final = tah, první interim = začátek řeči). Varianty v registru.
import type { CallContext } from '../../mode.ts';
import { gptTranscribeTurns } from './gpt-transcribe-turns.ts';
import { maiTurns } from './mai-turns.ts';

export type TurnHandlers = {
  /** Volající začal mluvit (pro skákání do řeči). */
  speechStarted(at: number): void;
  /** Hotová promluva volajícího. */
  turn(text: string, id: string, at: number): void;
  log(type: string, data: Record<string, unknown>): void;
};

export type TurnSource = { audio(frame: Buffer): void; close(): void };

const sources: Record<string, (context: CallContext, handlers: TurnHandlers) => TurnSource> = {
  'gpt-transcribe': gptTranscribeTurns,
  mai: maiTurns,
};

export function turnSource(name: string | null, context: CallContext, handlers: TurnHandlers): TurnSource {
  const create = sources[name ?? 'gpt-transcribe'];
  if (create === undefined) throw new Error(`Neznámý přepis ${name} (${Object.keys(sources).join(', ')})`);
  return create(context, handlers);
}
