// Rozhraní režimu hovoru. Režimy (GPT-Live, Realtime jako mozek, Realtime jako ucho a hlas) jsou moduly
// v registru; jádro hovoru (src/call) se podle nich nevětví.
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import type { OutboundAudio } from '../audio/outbound.ts';

export type CallContext = {
  call: string;
  journal: Journal;
  outbound: OutboundAudio;
  /** Ukončí hovor, až Bára domluví (nástroj end_call). */
  hangUp(reason: string): void;
  /** Volitelné přepínače z URL (`model`, `backend`, `region`); null = výchozí z nastavení. */
  option(name: CallOption): string | null;
};

/** Přepínače, které answer_url předává až do socketu. */
export const CALL_OPTIONS = ['model', 'backend', 'region'] as const;
export type CallOption = (typeof CALL_OPTIONS)[number];

export type ModeSession = {
  /** Rámec od volajícího: PCM16 mono 16 kHz, ~20 ms. */
  audio(frame: Buffer, at: number): void;
  /** Detektor energie: volající začal mluvit (pro značky úseků a skákání do řeči). */
  callerStarted(at: number): void;
  close(): void;
};

export type VoiceMode = {
  readonly name: string;
  open(context: CallContext): ModeSession;
};
