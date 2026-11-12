// Hlídač zaseknuté odpovědi Realtime: po `response.created` nepřijde do `timeoutMs` žádná položka ani delta
// (13. 11. 21 s ticha po tool_followup, dokud volající neřekl „Haló?“). Odpověď zrušíme a po jejím `response.done`
// pošleme `response.create` znovu, nejvýš 1× za sebou. Zapisuje `response_stalled`.
import type { ServerEvent } from '../../openai/event-socket.ts';

export type StallDeps = {
  send(event: { type: string; [key: string]: unknown }): unknown;
  log(type: string, data: Record<string, unknown>): void;
  timeoutMs?: number;
};

/** Události, že odpověď žije (položka, delta textu nebo argumentů nástroje). */
const ALIVE = new Set(['response.output_item.added', 'response.output_text.delta', 'response.function_call_arguments.delta', 'response.output_audio.delta']);
/** Nejdéle čekáme na `response.done` zrušené odpovědi, pak vytvoříme novou. */
const CANCEL_WAIT_MS = 1_500;

export function stallGuard({ send, log, timeoutMs = 3_000 }: StallDeps) {
  let timer: NodeJS.Timeout | null = null;
  let retryTimer: NodeJS.Timeout | null = null;
  let active: { id: string; at: number } | null = null;
  let retried = false;
  let retryPending = false;

  const stop = () => {
    if (timer !== null) clearTimeout(timer);
    timer = null;
  };
  const retry = () => {
    if (retryTimer !== null) clearTimeout(retryTimer);
    retryTimer = null;
    if (!retryPending) return;
    retryPending = false;
    send({ type: 'response.create' });
  };

  function stalled(): void {
    if (active === null) return;
    log('response_stalled', { response: active.id, waited_ms: Date.now() - active.at, retry: !retried });
    if (retried) return;
    retried = true;
    retryPending = true;
    send({ type: 'response.cancel', response_id: active.id });
    retryTimer = setTimeout(retry, CANCEL_WAIT_MS);
  }

  return {
    observe(event: ServerEvent): void {
      switch (event.type) {
        case 'response.created':
          stop();
          active = { id: String(event.response?.id), at: Date.now() };
          timer = setTimeout(stalled, timeoutMs);
          return;
        case 'response.done':
          stop();
          if (retryPending && String(event.response?.id) === active?.id) retry();
          active = null;
          return;
        case 'input_audio_buffer.speech_started':
          // Volající mluví: server odpověď sám zruší, nic nehlídáme ani neopakujeme.
          stop();
          retryPending = false;
          retried = false;
          return;
        default:
          if (ALIVE.has(event.type) && String(event.response_id ?? '') === active?.id) {
            stop();
            retried = false;
          }
      }
    },
    close(): void {
      stop();
      if (retryTimer !== null) clearTimeout(retryTimer);
    },
  };
}
