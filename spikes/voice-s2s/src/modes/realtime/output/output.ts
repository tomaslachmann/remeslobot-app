// Kdo v režimech Realtime mluví (`?tts=`): `realtime` = zvuk přímo z modelu (výchozí), `azure` = model
// odpovídá textem a ten po větách čte Azure TTS rodilým českým hlasem, `gemini` = text čte Gemini TTS (Gemini API), `vertex` = totéž přes Agent Platform. Varianty v registru.
import type { OutboundAudio } from '../../../audio/outbound.ts';
import type { OptionOf } from '../../mode.ts';
import type { ServerEvent } from '../../../openai/event-socket.ts';
import { azureTextOutput } from './azure-text.ts';
import { geminiTextOutput } from './gemini-text.ts';
import { modelAudioOutput } from './model-audio.ts';
import { vertexTextOutput } from './vertex-text.ts';

export type OutputDeps = {
  outbound: OutboundAudio;
  label: string;
  send(event: { type: string; [key: string]: unknown }): string;
  log(type: string, data: Record<string, unknown>): void;
  /** Bára domluvila odpověď (přepis zvuku nebo text pro TTS). */
  spoken(text: string, responseId: string, itemId: string, at: number): void;
  option: OptionOf;
  checkContext?: () => unknown;
};

export type VoiceOutput = {
  /** Pole session.update: výstupní modalita a případně formát a hlas zvuku. */
  readonly session: Record<string, unknown>;
  /** Doplněk instrukcí modelu jen pro tuto variantu výstupu. */
  readonly instructions?: string;
  /** Zpracuje událost výstupu; false = událost patří jinam. */
  handle(event: ServerEvent, at: number): boolean;
  /** Volající začal mluvit: umlčet Báru. */
  bargeIn(at: number): void;
  /** Konec hovoru: uvolnit spojení výstupu (např. syntetizéry Azure). */
  close?(): void;
};

const outputs: Record<string, (deps: OutputDeps) => VoiceOutput> = { realtime: modelAudioOutput, azure: azureTextOutput, gemini: geminiTextOutput, vertex: vertexTextOutput };

export function voiceOutput(name: string | null, deps: OutputDeps): VoiceOutput {
  const create = outputs[name ?? 'realtime'];
  if (create === undefined) throw new Error(`Neznámý hlas ${name} (${Object.keys(outputs).join(', ')})`);
  return create(deps);
}
