import type { ServerEvent } from '../../openai/event-socket.ts';

/** Jedna odpověď může dostat completed a později cancelled. Vedlejší účinky provedeme jen jednou. */
export function responseEvents() {
  const started = new Set<string>();
  const finished = new Set<string>();

  return (event: ServerEvent): boolean => {
    const id = event.response?.id;
    if (typeof id !== 'string') return true;
    if (event.type === 'response.created') {
      if (started.has(id) || finished.has(id)) return false;
      started.add(id);
    }
    if (event.type === 'response.done') {
      if (finished.has(id)) return false;
      started.delete(id);
      finished.add(id);
    }
    return true;
  };
}
