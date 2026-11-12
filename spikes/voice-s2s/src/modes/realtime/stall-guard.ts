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
/** Chybějící potvrzení zrušení zalogujeme; novou odpověď neposíláme naslepo. */
const CANCEL_WAIT_MS = 1_500;

export function stallGuard({ send, log, timeoutMs = 3_000 }: StallDeps) {
  let timer: NodeJS.Timeout | null = null;
  let retryTimer: NodeJS.Timeout | null = null;
  let active: { id: string; at: number } | null = null;
  let retried = false;
  let retryPending: string | null = null;
  let closed = false;

  const stop = () => {
    if (timer !== null) clearTimeout(timer);
    timer = null;
  };
  const clearRetry = () => {
    if (retryTimer !== null) clearTimeout(retryTimer);
    retryTimer = null;
    retryPending = null;
  };

  function stalled(): void {
    if (active === null) return;
    log('response_stalled', { response: active.id, waited_ms: Date.now() - active.at, retry: !retried });
    if (retried) return;
    retried = true;
    retryPending = active.id;
    send({ type: 'response.cancel', response_id: active.id });
    retryTimer = setTimeout(() => {
      retryTimer = null;
      log('response_cancel_timeout', { response: retryPending });
    }, CANCEL_WAIT_MS);
  }

  return {
    observe(event: ServerEvent): void {
      if (closed) return;
      switch (event.type) {
        case 'response.created':
          if (String(event.response?.id) === active?.id) return;
          stop();
          clearRetry();
          active = { id: String(event.response?.id), at: Date.now() };
          timer = setTimeout(stalled, timeoutMs);
          return;
        case 'response.done': {
          const id = String(event.response?.id);
          if (id !== active?.id) return;
          stop();
          active = null;
          const retry = retryPending === id && event.response?.status === 'cancelled';
          clearRetry();
          if (retry) send({ type: 'response.create' });
          return;
        }
        case 'input_audio_buffer.speech_started':
          // Volající mluví: zrušení řídí hlasový výstup/server, nic neopakujeme.
          stop();
          clearRetry();
          retried = false;
          return;
        default:
          if (ALIVE.has(event.type) && String(event.response_id ?? '') === active?.id) {
            stop();
            if (retryPending === null) retried = false;
          }
      }
    },
    close(): void {
      closed = true;
      stop();
      clearRetry();
    },
  };
}
