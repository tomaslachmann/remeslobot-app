// Mozek režimu pipeline (`?brain=`): text volajícího → streamovaný text Báry s mock nástroji.
// Varianty (luna přes OpenAI Responses, haiku a sonnet přes Anthropic Messages) jsou moduly v registru;
// každá drží historii hovoru ve tvaru svého API a smyčku nástrojů. Jádro pipeline se podle nich nevětví.
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import type { Tool, ToolContext } from '../tools/tool.ts';
import { anthropicBrain } from './anthropic/anthropic-brain.ts';
import { lunaBrain } from './luna/luna-brain.ts';

/** Kam mozek posílá výstup jednoho tahu; kolo = jedno volání API (před nástrojem a po něm). */
export type BrainSink = {
  text(delta: string, round: number): void;
  roundDone(round: number): void;
};

export type BrainSetup = {
  system: string;
  tools: readonly Tool[];
  /** Přepínač úsilí (`?effort=`); null = výchozí varianty. */
  effort: string | null;
  context: ToolContext & { journal: Journal; mode: string };
};

export type Brain = {
  readonly model: string;
  /** Jeden tah: promluva volajícího → odpověď (i přes víc kol s nástroji). Přerušení přes signal. */
  turn(userText: string, sink: BrainSink, signal: AbortSignal): Promise<void>;
};

const brains: Record<string, (setup: BrainSetup) => Brain> = {
  luna: lunaBrain,
  haiku: (setup) => anthropicBrain('claude-haiku-5-5', setup),
  sonnet: (setup) => anthropicBrain('claude-sonnet-5-5', setup),
};

export function brainNamed(name: string | null, setup: BrainSetup): Brain {
  const create = brains[name ?? 'haiku'];
  if (create === undefined) throw new Error(`Neznámý mozek ${name} (${Object.keys(brains).join(', ')})`);
  return create(setup);
}
