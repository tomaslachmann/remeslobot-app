import type { OutboundAudio } from '../../../audio/outbound.ts';
import type { OptionOf } from '../../mode.ts';
import type { ServerEvent } from '../../../openai/event-socket.ts';
import type { JudgeContext, ResponsePhase } from './judge-context.ts';
import { azureTextOutput } from './azure-text.ts';
import { geminiTextOutput } from './gemini-text.ts';
import { modelAudioOutput } from './model-audio.ts';
import { vertexTextOutput } from './vertex-text.ts';

export type OutputDeps = {
  outbound: OutboundAudio;
  label: string;
  send(event: { type: string; [key: string]: unknown }): string;
  log(type: string, data: Record<string, unknown>): void;
  /** Validated generated text, not a guarantee it was heard by the caller. */
  spoken(text: string, responseId: string, itemId: string, at: number): void;
  option: OptionOf;
  checkContext?: (responseId: string) => JudgeContext;
  /** Queues a phase tag for the next explicitly requested Realtime response. */
  tagNextResponse?: (phase: ResponsePhase, instructions: string) => void;
  clearPendingResponseTags?: () => void;
  /** Platné instrukce relace (i s oddílem výstupu); opravná odpověď je dostane celé. */
  instructions?: () => string;
  /** Šablona předání z kódu, když neprojde ani opravná odpověď; null = jen zmlknout. */
  handoffPhrase?: string | null;
  /** Předání hovoru po šabloně: vzkaz řemeslníkovi a zavěšení. */
  handOff?: () => void;
};

export type VoiceOutput = {
  readonly session: Record<string, unknown>;
  readonly instructions?: string;
  handle(event: ServerEvent, at: number): boolean;
  bargeIn(at: number): void;
  /** Vysloví pevnou větu z kódu (úvodní věta, šablona předání); jen výstupy s vlastním hlasem. */
  say?(text: string, id: string): void;
  /** Výstup má rozpracovanou řeč, která ještě nezní (kontrola věty, syntéza). */
  busy?(): boolean;
  close?(): void;
};

const outputs: Record<string, (deps: OutputDeps) => VoiceOutput> = {
  realtime: modelAudioOutput,
  azure: azureTextOutput,
  gemini: geminiTextOutput,
  vertex: vertexTextOutput,
};

export function voiceOutput(name: string | null, deps: OutputDeps): VoiceOutput {
  const create = outputs[name ?? 'realtime'];
  if (create === undefined) throw new Error(`Neznámý hlas ${name} (${Object.keys(outputs).join(', ')})`);
  return create(deps);
}
