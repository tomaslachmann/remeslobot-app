// Rozhraní režimu odpovědi. Režimy (echo, model) jsou moduly v registru, jádro hovoru se podle nich nevětví.
export type Turn = { role: 'user' | 'assistant'; content: string };

export type ReplySink = {
  /** První kus odpovědi (u modelu první textový token). */
  firstToken(at: number): void;
  /** Hotová věta, kterou jde hned přehrát. */
  sentence(text: string, at: number): void;
};

export type ReplyUsage = { inputTokens: number; outputTokens: number };

export type ReplyResult = { text: string; usage: ReplyUsage | null };

export type ReplyStrategy = {
  readonly name: string;
  respond(history: readonly Turn[], sink: ReplySink): Promise<ReplyResult>;
};
