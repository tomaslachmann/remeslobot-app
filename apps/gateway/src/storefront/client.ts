import type { StorefrontEvent } from '@remeslobot/contracts';

const view = document.querySelector<HTMLElement>('#storefront-live');
const replies = document.querySelector<HTMLElement>('#storefront-replies');
const typing = document.querySelector<HTMLElement>('#storefront-typing');

if (view?.dataset.slug && view.dataset.gateway && replies && typing) {
  const url = new URL(`/storefront/live/${encodeURIComponent(view.dataset.slug)}`, new URL(view.dataset.gateway, location.href));
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
  const seen = new Set<string>();
  let cursor = '0:0';
  let retry = 500;
  let socket: WebSocket | undefined;
  let reconnect: number | undefined;

  const connect = () => {
    url.searchParams.set('after', cursor);
    socket = new WebSocket(url);
    socket.onmessage = ({ data }) => {
      const event = JSON.parse(String(data)) as StorefrontEvent;
      if (event.type === 'typing') {
        typing.textContent = event.active ? 'Bára píše…' : '';
      }
      if (event.type === 'message') {
        cursor = event.cursor;
        if (seen.has(event.id)) return;
        seen.add(event.id);
        const reply = document.createElement('p');
        reply.textContent = event.text;
        replies.append(reply);
      }
    };
    socket.onopen = () => { retry = 500; };
    socket.onclose = ({ code }) => {
      typing.textContent = '';
      if (code === 1008) return;
      reconnect = window.setTimeout(connect, retry);
      retry = Math.min(5_000, retry * 2);
    };
  };

  window.addEventListener('pagehide', () => {
    window.clearTimeout(reconnect);
    if (socket) {
      socket.onclose = null;
      socket.close();
    }
  });
  window.addEventListener('pageshow', ({ persisted }) => { if (persisted) connect(); });
  connect();
}
