// Rozhraní přepisu řeči. Poskytovatelé (Deepgram, Azure, OpenAI) jsou moduly v registru a převádějí
// své zprávy na společné události; jádro hovoru se podle poskytovatele nevětví.
export type TranscriptEvent = {
  kind: 'interim' | 'final';
  text: string;
  /** Začátek a konec řeči v sekundách audia od začátku streamu. */
  start: number;
  end: number;
  /** Kam až poskytovatel zvuk zpracoval (pro zpoždění interim); jinak `end`. */
  processedUntil?: number;
  /** Konec promluvy podle poskytovatele (Deepgram speech_final, Azure recognized, OpenAI completed). */
  endOfUtterance: boolean;
  confidence?: number;
};

export type TranscriberHandlers = {
  transcript(event: TranscriptEvent): void;
  /** Záložní konec promluvy bez nového textu (Deepgram UtteranceEnd). */
  utteranceEnd(lastWordEnd: number): void;
  /** Poskytovatelská událost do deníku (otevření spojení, začátek řeči…). */
  note(type: string, data: Record<string, unknown>): void;
  failed(reason: string): void;
};

export type TranscriberOptions = {
  /** Nápověda slovníku (Deepgram keyterm, Azure phrase list, OpenAI keywords); prázdné = bez nápovědy. */
  hints: readonly string[];
  /** Ticho, po kterém poskytovatel ukončí promluvu. */
  endpointingMs: number;
  /** Jen OpenAI (vlastní VAD, spike #109): po tolika ms souvislé řeči vynutit commit; chybí nebo 0 = vypnuto. */
  maxSegmentMs?: number;
};

export type Transcriber = { send(audio: Buffer): void; close(): void };

export type TranscriberFactory = {
  readonly name: string;
  open(handlers: TranscriberHandlers, options: TranscriberOptions): Transcriber;
};
