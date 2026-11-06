import type { ConversationStreamMessage } from '@remeslobot/contracts';

/** Jak dlouho se po prvním výpadku čeká a nejdéle mezi pokusy. */
export const FIRST_RETRY_MS = 1_000;
export const LONGEST_RETRY_MS = 30_000;

/** Kód zavření 1008: porušení pravidel, tady odmítnuté přihlášení. */
const REFUSED_CODE = 1008;

/** Část WebSocketu, kterou spojení potřebuje. */
export type SocketLike = {
  onopen: (() => void) | null;
  onmessage: ((event: { data?: unknown }) => void) | null;
  onclose: ((event?: { code?: number }) => void) | null;
  close: () => void;
};

export type ConversationListener = {
  onMessage: (message: ConversationStreamMessage) => void;
  /** Spojení je otevřené: co přišlo mimo něj, je potřeba dočíst. */
  onOpen: () => void;
  /** Spojení spadlo nebo bylo odmítnuto: rozepsaný text už nedorazí. */
  onClose: () => void;
};

/** Otevře stream rozhovoru firmy; vrátí funkci, která ho zavře. */
export type OpenConversationSocket = (companyId: string, listener: ConversationListener) => () => void;

type Connection = {
  url: string;
  token: () => string | null;
  /** Hlavičky jde v React Native předat třetím argumentem `WebSocket`; token v adrese být nesmí. */
  open: (url: string, headers: { Authorization: string }) => SocketLike;
};

/**
 * Stream rozhovoru z gateway (`/conversation/{firma}`, #219). Spojení je jen ke čtení. Po pádu se
 * samo obnoví s rostoucím čekáním a po každém otevření hlásí `onOpen`, ať si aplikace dočte, co
 * zmeškala. Bez tokenu se nepřipojuje.
 */
export function conversationSocket({ url, token, open }: Connection): OpenConversationSocket {
  return (companyId, listener) => {
    let socket: SocketLike | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let wait = FIRST_RETRY_MS;
    let closed = false;

    const connect = () => {
      const current = token();
      if (current === null) return;
      const opened = open(`${url}/conversation/${encodeURIComponent(companyId)}`, { Authorization: `Bearer ${current}` });
      opened.onopen = () => {
        wait = FIRST_RETRY_MS;
        listener.onOpen();
      };
      opened.onmessage = ({ data }) => {
        const message = parsed(data);
        if (message !== null) listener.onMessage(message);
      };
      opened.onclose = (event) => {
        if (closed) return;
        listener.onClose();
        // Gateway spojení odmítla, opakování nepomůže. Další pokus až s návratem do aplikace.
        if (event?.code === REFUSED_CODE) return;
        timer = setTimeout(connect, wait);
        wait = Math.min(wait * 2, LONGEST_RETRY_MS);
      };
      socket = opened;
    };
    connect();

    return () => {
      closed = true;
      if (timer !== null) clearTimeout(timer);
      socket?.close();
    };
  };
}

/** Zpráva podle kontraktu; cokoli jiného (novější server, poškozená data) se přeskočí. */
function parsed(data: unknown): ConversationStreamMessage | null {
  if (typeof data !== 'string') return null;
  try {
    const message: unknown = JSON.parse(data);
    const known = typeof message === 'object' && message !== null && 'type' in message;

    return known ? (message as ConversationStreamMessage) : null;
  } catch {
    return null;
  }
}
