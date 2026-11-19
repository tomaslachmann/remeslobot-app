import type { StorefrontAuthor, StorefrontEvent } from '@remeslobot/contracts';

// Běží v prohlížeči jako obyčejný skript: žádné importy kódu, jen typy.
const view = document.querySelector<HTMLElement>('#storefront-live');
const replies = document.querySelector<HTMLElement>('#storefront-replies');
const typing = document.querySelector<HTMLElement>('#storefront-typing');

const FIRST_RETRY_MS = 500;
const MAX_RETRY_MS = 30_000;
/** Po tolika pokusech bez jediné doručené události se čeká, až se zákazník vrátí na stránku. */
const MAX_FAILED_ATTEMPTS = 8;

/** Server spojení ukončil záměrně (přístup, dlouhý klid); znovu až po návratu na stránku. */
const STAY_CLOSED = [1000, 1008];

/** Kdo zprávu napsal; parťák je k jménu označený jako AI (pevná hranice: zákazník vždy pozná, že mluví s AI). */
const signature = ({ kind, name }: StorefrontAuthor) => (kind === 'assistant' ? `${name} (AI)` : name);

if (view?.dataset.slug && view.dataset.gateway && view.dataset.assistant && replies && typing) {
  const writing = `${view.dataset.assistant} píše…`;
  const url = new URL(`/storefront/live/${encodeURIComponent(view.dataset.slug)}`, new URL(view.dataset.gateway, location.href));
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
  const seen = new Set<string>();
  let cursor = '0:0';
  let retry = FIRST_RETRY_MS;
  let failures = 0;
  let socket: WebSocket | undefined;
  let reconnect: number | undefined;

  const connect = () => {
    url.searchParams.set('after', cursor);
    const current = new WebSocket(url);
    socket = current;
    current.onmessage = ({ data }) => {
      retry = FIRST_RETRY_MS;
      failures = 0;
      const event = JSON.parse(String(data)) as StorefrontEvent;
      if (event.type === 'typing') {
        typing.textContent = event.active ? writing : '';
      }
      if (event.type === 'message') {
        cursor = event.cursor;
        if (seen.has(event.id)) return;
        seen.add(event.id);
        const reply = document.createElement('p');
        reply.textContent = `${signature(event.author)}: ${event.text}`;
        replies.append(reply);
      }
    };
    current.onclose = ({ code }) => {
      socket = undefined;
      typing.textContent = '';
      failures += 1;
      if (STAY_CLOSED.includes(code) || failures >= MAX_FAILED_ATTEMPTS) return;
      const delay = retry / 2 + Math.random() * (retry / 2);
      retry = Math.min(MAX_RETRY_MS, retry * 2);
      reconnect = window.setTimeout(() => {
        reconnect = undefined;
        connect();
      }, delay);
    };
  };

  const stop = () => {
    window.clearTimeout(reconnect);
    reconnect = undefined;
    if (socket) {
      socket.onclose = null;
      socket.close();
      socket = undefined;
    }
    typing.textContent = '';
  };

  const resume = () => {
    if (document.visibilityState === 'hidden' || socket || reconnect !== undefined) return;
    retry = FIRST_RETRY_MS;
    failures = 0;
    connect();
  };

  window.addEventListener('pagehide', stop);
  window.addEventListener('pageshow', ({ persisted }) => { if (persisted) resume(); });
  window.addEventListener('focus', resume);
  // Skrytá karta zbytečně zatěžuje server; po návratu se dočte, co zmeškala.
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      stop();
    } else {
      resume();
    }
  });
  resume();
}
