// Rozhraní syntézy. Varianty (Vonage talk, zvuk do WebSocketu, suchý běh) jsou moduly v registru.
import type WebSocket from 'ws';

export type SpeechContext = { call: string | null; socket: WebSocket };

export type SpeechTiming = {
  text: string;
  /** Kdy šel požadavek do syntézy (u talk po případném čekání na předchozí větu). */
  sent_at: number;
  /** Kdy syntéza nebo API odpověděly. */
  responded_at: number;
  /** Varianta B: první bajt zvuku odeslaný do WebSocketu. */
  first_audio_at?: number;
  /** Odhad, do kdy Bára mluví (pro hlídání ozvěny). */
  speaking_until: number;
  http?: number;
  waited_ms?: number;
  error?: string;
};

export type SpeechOutput = {
  readonly name: string;
  speak(text: string, context: SpeechContext): Promise<SpeechTiming>;
};

/** Hrubý odhad délky české řeči syntézy: ~60 ms na znak a rezerva (raději kratší, ať se nezahodí volající). */
export function estimatedSpeechMs(text: string): number {
  return 300 + text.length * 60;
}
