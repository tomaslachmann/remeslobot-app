// Rozhraní syntézy. Varianty (Vonage talk, zvuk do WebSocketu, suchý běh) jsou moduly v registru.
import type WebSocket from 'ws';

export type SpeechContext = {
  call: string | null;
  socket: WebSocket;
  /** Pořadí výměny; přerušená výměna už další věty nepřehrává. */
  exchange: number;
  /** Hlas z answer_url (`?voice=`); null = výchozí hlas syntézy. */
  voice: string | null;
};

export type SpeechTiming = {
  text: string;
  /** Kdy šel požadavek do syntézy (u talk po případném čekání na předchozí větu). */
  sent_at: number;
  /** Kdy syntéza nebo API odpověděly (u varianty B první bajt zvuku ze syntézy). */
  responded_at: number;
  /** Varianta B: první bajt zvuku odeslaný do WebSocketu. */
  first_audio_at?: number;
  /** Varianta B: kdy přišel celý zvuk a jak je dlouhý. */
  done_at?: number;
  audio_ms?: number;
  /** Odhad, do kdy Bára mluví (pro hlídání ozvěny a barge-in). */
  speaking_until: number;
  http?: number;
  waited_ms?: number;
  /** Přemosťovací fráze před odpovědí (`?bridge=1`). */
  bridge?: true;
  /** Věta se nepřehrála nebo přehrávání skončilo, protože volající skočil do řeči. */
  barge_in?: 'skipped' | 'cut';
  error?: string;
};

export type SpeechOutput = {
  readonly name: string;
  speak(text: string, context: SpeechContext): Promise<SpeechTiming>;
  /** Navázání spojení předem (TLS), ať první věta nečeká na handshake. */
  prewarm?(): Promise<void>;
  /** Krátký text (přemosťovací fráze) syntetizuje předem, ať jde do hovoru hned. */
  precache?(text: string, voice: string | null): Promise<void>;
  /** Barge-in: zastaví přehrávání. Null = Bára nemluvila; jinak slib s výsledkem zastavení. */
  interrupt?(context: SpeechContext): Promise<{ http?: number }> | null;
};

/** Hrubý odhad délky české řeči syntézy: ~60 ms na znak a rezerva (raději kratší, ať se nezahodí volající). */
export function estimatedSpeechMs(text: string): number {
  return 300 + text.length * 60;
}
