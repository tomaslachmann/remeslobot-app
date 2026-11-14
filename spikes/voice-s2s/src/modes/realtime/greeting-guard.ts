// Překryv při pozdravu (`greet=model`): volající řekne „Dobrý den“ přes pozdrav Báry. Skočení do řeči během pozdravu
// i během úvodní věty z kódu (`greet=code`) se neprovede hned: když řeč volajícího skončí do `graceMs` (krátké pozdravení), pozdrav doběhne a odpověď, kterou
// server kvůli tomu vytvoří, se zruší. Mluví-li volající déle než `graceMs`, jde o skutečné přerušení a Bára zmlkne.
import type { ServerEvent } from '../../openai/event-socket.ts';

export type GreetingDeps = {
  /** Úvodní větu říká relace (jinak hlídač nic nedělá). */
  enabled: boolean;
  /** Pozdrav je odpověď modelu (výchozí). U věty z kódu žádná odpověď není: pozdrav trvá, dokud věta zní nebo se chystá. */
  byModel?: boolean;
  /** Bára právě mluví (fronta zvuku). */
  playing(): boolean;
  send(event: { type: string; [key: string]: unknown }): unknown;
  /** Skutečné přerušení pozdravu. */
  interrupt(at: number): void;
  log(type: string, data: Record<string, unknown>): void;
  graceMs?: number;
};

export function greetingGuard({ enabled, byModel = true, playing, send, interrupt, log, graceMs = 1_200 }: GreetingDeps) {
  // Věta z kódu nemá odpověď modelu: první odpověď relace už pozdrav není.
  let greetingId: string | null = byModel ? null : 'code';
  let greetingDone = !byModel;
  let over = !enabled;
  let timer: NodeJS.Timeout | null = null;
  let ignoredAt: number | null = null;
  let suppressNext = false;

  /** Pozdrav trvá, dokud neskončila jeho odpověď a nedohrála fronta zvuku. */
  const active = (): boolean => {
    if (over) return false;
    if (greetingDone && !playing()) over = true;
    return !over;
  };

  return {
    /** Událost Realtime; vrací true, když se skočení do řeči má zpracovat až později (hlídač ho převzal). */
    observe(event: ServerEvent, at: number): boolean {
      if (over) return false;
      switch (event.type) {
        case 'response.created': {
          const id = String(event.response?.id);
          if (greetingId === null) greetingId = id;
          else if (suppressNext) {
            suppressNext = false;
            send({ type: 'response.cancel', response_id: id });
            log('greeting_overlap_response_cancelled', { response: id });
          }
          return false;
        }
        case 'response.done':
          if (String(event.response?.id) === greetingId) greetingDone = true;
          return false;
        case 'input_audio_buffer.speech_started':
          if (!active() || timer !== null) return false;
          ignoredAt = at;
          timer = setTimeout(() => {
            timer = null;
            log('greeting_interrupted', { after_ms: graceMs });
            interrupt(Date.now());
          }, graceMs);
          return true;
        case 'input_audio_buffer.speech_stopped':
          if (timer === null) return false;
          clearTimeout(timer);
          timer = null;
          suppressNext = true;
          log('greeting_overlap_ignored', { speech_ms: at - (ignoredAt ?? at) });
          return true;
        default:
          return false;
      }
    },
    close(): void {
      if (timer !== null) clearTimeout(timer);
    },
  };
}
