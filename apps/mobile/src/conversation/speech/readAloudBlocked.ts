import type { ConversationDay } from '@/conversation/conversationSource';

/**
 * Proč teď nejde číst nahlas (#2471), věta ze serveru; `undefined`, když číst jde. Stav patří firmě a server ho dává
 * ke každé odpovědi, kterou jde přečíst. Platí ta nejnovější: starší záznamy v telefonu nesou stav z doby, kdy přišly.
 */
export const readAloudBlocked = (pages: readonly ConversationDay[]): string | undefined =>
  pages
    .map(({ entries }) => entries.findLast((entry) => entry.read_aloud))
    .find((entry) => entry !== undefined)?.read_aloud_blocked;
