import type { RoleSpend, SessionConfig } from '@remeslobot/contracts';

/** Volání z odpovědi mozku. Kdo ho provede, říká `executed_by` nástroje v konfiguraci relace. */
export type BrainToolCall = { toolCallId: string; name: string; input: Record<string, unknown> };

/**
 * Jak odpověď skončila. Volání nástrojů má jen dokončená odpověď: zrušená nebo nedokončená nesmí nic
 * provést (PoC #1006). Přijdou najednou, takže po posledním výsledku jde jednou říct „pokračuj“.
 */
export type ResponseOutcome =
  | { status: 'completed'; toolCalls: BrainToolCall[] }
  | { status: 'cancelled' | 'incomplete' | 'failed' };

/** Doménové události mozku. `itemId` je položka historie relace, `responseId` jedna odpověď. */
export type BrainHandlers = {
  speechStarted(event: { itemId: string }): void;
  speechStopped(event: { itemId: string }): void;
  /** `null` = promluva, kterou se nepodařilo přepsat (`skipped_seqs` v kontraktu /end). */
  callerTranscribed(event: { itemId: string; text: string | null }): void;
  responseStarted(event: { responseId: string }): void;
  textDelta(event: { responseId: string; itemId: string; text: string }): void;
  /** Celý text položky, ne poslední kus. */
  textFinished(event: { responseId: string; itemId: string; text: string }): void;
  /** Bez ohlášené spotřeby je útrata `null`, tedy neznámá, ne nulová. */
  responseFinished(event: { responseId: string; spend: RoleSpend | null } & ResponseOutcome): void;
  /** Relace skončila, aniž bychom ji zavřeli; další událost už nepřijde. */
  failed(): void;
};

/** Povely běžící relaci. */
export type BrainSession = {
  /** Rámec volajícího z médií (PCM16 mono, 16 kHz); převzorkování je věc poskytovatele. */
  audio(pcm: Buffer): void;
  /** Bez instrukce platí instrukce relace. */
  createResponse(instructions?: string): void;
  /** Zrušení potvrdí až `responseFinished`. */
  cancelResponse(responseId: string): void;
  /** Sám odpověď nespustí, tu vytvoří `createResponse`. */
  returnToolResult(toolCallId: string, text: string): void;
  deleteItem(itemId: string): void;
  /** V historii zůstane jen `text`, tedy to, co z odpovědi zaznělo. */
  truncateItem(itemId: string, text: string): void;
  close(): void;
};

/**
 * Poskytovatel mozku: otevře relaci a její události přeloží. Tvar jeho API zná jen on (ADR 0041).
 * Jádro ho otevírá přes `openBrain`, zdvojené a pozdní události tedy hlídat nemusí.
 */
export type Brain = (config: Pick<SessionConfig, 'instructions' | 'tools'>, handlers: BrainHandlers) => BrainSession;
