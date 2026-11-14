// Rozhraní režimu hovoru. Režimy (GPT-Live, Realtime jako mozek, Realtime jako ucho a hlas) jsou moduly
// v registru; jádro hovoru (src/call) se podle nich nevětví.
import type { Journal } from '../../../voice-latency/src/metrics/journal.ts';
import type { OutboundAudio } from '../audio/outbound.ts';
import type { CallerProfile } from '../callers/profiles.ts';

export type CallContext = {
  call: string;
  journal: Journal;
  outbound: OutboundAudio;
  /** Ukončí hovor, až Bára domluví (nástroj end_call). */
  hangUp(reason: string): void;
  /** Volitelné přepínače z URL (`model`, `backend`, `region`, `greet`, `prewarm`); null = výchozí z nastavení. */
  option: OptionOf;
  /** Profil volajícího podle čísla z /answer; null = neznámé nebo skryté číslo. */
  profile: CallerProfile | null;
  /** Číslo volajícího (Vonage `from`, jen číslice, E.164 bez „+“); null = skryté. Server ho doplní do record_inquiry. */
  callerNumber: string | null;
};

export type OptionOf = (name: CallOption) => string | null;

/** Přepínače, které answer_url předává až do socketu. */
export const CALL_OPTIONS = ['model', 'backend', 'region', 'greet', 'prewarm', 'history', 'tools', 'tts', 'azure', 'brain', 'effort', 'barge', 'stt', 'rate', 'gmodel', 'gvoice', 'gapi', 'gsplit', 'vregion', 'vad', 'prompt', 'silence', 'check'] as const;
export type CallOption = (typeof CALL_OPTIONS)[number];

export type ModeSession = {
  /** Rámec od volajícího: PCM16 mono 16 kHz, ~20 ms. */
  audio(frame: Buffer, at: number): void;
  /** Detektor energie: volající začal mluvit (pro značky úseků a skákání do řeči). */
  callerStarted(at: number): void;
  /** Vnější detektor (`barge=mai`) chce Báru umlčet: clear, zrušit odpověď a syntézu. Bez něj jen clear. */
  interrupt?(at: number): void;
  /** Bára má ještě co říct, i když zrovna nezní (věta čeká na soudce nebo na syntézu); zavěšení na to počká. */
  speaking?(): boolean;
  close(): void;
};

export type VoiceMode = {
  readonly name: string;
  open(context: CallContext): ModeSession;
};
