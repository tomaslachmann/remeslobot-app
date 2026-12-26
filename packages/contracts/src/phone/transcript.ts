/** `POST /internal/phone/calls/{call_id}/utterances` (`phone/transcript.json`). */
export type CallerUtterance = { seq: number; text: string; speech_started_at: string; speech_ended_at: string };

export type ReplySentence =
  | { state: 'spoken'; text: string }
  // Jen celé věty, které zazněly; prázdný text, když žádná.
  | { state: 'interrupted'; text: string }
  | { state: 'unspoken'; text: string }
  | { state: 'rejected'; text: string; reason: string; possibly_heard: boolean };

export const REPLY_ORIGINS = ['brain', 'code'] as const;

/** `POST /internal/phone/calls/{call_id}/sentences`: jedna odpověď Báry. */
export type SpokenReply = {
  seq: number;
  origin: (typeof REPLY_ORIGINS)[number];
  /** `seq` odpovědi, kterou opravuje; `null` = není to oprava. */
  repairs_seq: number | null;
  sentences: ReplySentence[];
};

export type RecordedMessage = { message_id: string; backend_ms?: number };
