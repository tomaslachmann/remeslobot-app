// Kdo řekne úvodní větu hovoru v režimech Realtime (`&greet=`). Varianty v registru:
// - bez přepínače: pevný `talk` ve Vonage (NCCO), relace nic neříká;
// - `model`: pozdrav napíše model hned po otevření relace (s profilem jménem);
// - `code`: úvodní věta s oznámením AI je z kódu (u `tools=backend` z backendu), vysloví ji hlas z cache
//   a do rozhovoru Realtime se zapíše jako zpráva asistentky, takže model navazuje až po ní (#1006).
import { greetingInstructions } from '../../../callers/profile-prompt.ts';
import type { CallerProfile } from '../../../callers/profiles.ts';
import type { ResponsePhase } from '../output/judge-context.ts';

export type GreetingStart = {
  send(event: { type: string; [key: string]: unknown }): unknown;
  log(type: string, data: Record<string, unknown>): void;
  /** Platné instrukce relace. */
  instructions: string;
  profile: CallerProfile | null;
  /** Úvodní věta z kódu. */
  opening: string;
  tagNextResponse(phase: ResponsePhase, instructions: string): void;
  /** Vysloví pevnou větu hlasem výstupu; null = výstup vlastní hlas pro pevné věty nemá. */
  say: ((text: string, id: string) => void) | null;
};

export type Greeting = {
  readonly name: string;
  /** Pozdrav je odpověď modelu (hlídač překryvu pozdravu se řídí jejím ID). */
  readonly byModel: boolean;
  /** Úvodní větu říká relace: krátké „Dobrý den“ volajícího přes ni ji nemá utnout (greeting-guard). */
  readonly protectsOpening: boolean;
  /** Voláno hned po `session.update`. */
  start(deps: GreetingStart): void;
};

const byVonage: Greeting = { name: 'talk', byModel: false, protectsOpening: false, start() {} };

const byModel: Greeting = {
  name: 'model',
  byModel: true,
  protectsOpening: true,
  start({ send, log, instructions, profile, tagNextResponse }) {
    const prompt = `${instructions}${greetingInstructions(profile)}`;
    tagNextResponse('greeting', prompt);
    send({ type: 'response.create', response: { instructions: prompt } });
    log('greeting_requested', { profile: profile !== null });
  },
};

const byCode: Greeting = {
  name: 'code',
  byModel: false,
  protectsOpening: true,
  start({ send, log, opening, say }) {
    if (say === null) throw new Error('greet=code chce hlas mimo model (tts=vertex|gemini|azure)');
    say(opening, 'opening');
    send({ type: 'conversation.item.create', item: { type: 'message', role: 'assistant', content: [{ type: 'output_text', text: opening }] } });
    log('greeting_from_code', { chars: opening.length });
  },
};

const greetings: readonly Greeting[] = [byModel, byCode];

export function greetingNamed(name: string | null): Greeting {
  if (name === null) return byVonage;
  const greeting = greetings.find((candidate) => candidate.name === name);
  if (greeting === undefined) throw new Error(`Neznámý pozdrav ${name} (${greetings.map((g) => g.name).join(', ')})`);
  return greeting;
}
