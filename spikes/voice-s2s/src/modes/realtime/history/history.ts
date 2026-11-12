// Jak Realtime drží historii hovoru (`?history=`): `audio` = jak ji server sám vede (výchozí),
// `text` = zvukové položky po kole nahradit přepisem (text-history.ts). Varianty v registru.
import type { ServerEvent } from '../../../openai/event-socket.ts';
import type { RealtimeSession } from '../realtime-session.ts';
import { TextHistory } from './text-history.ts';

export type HistoryStrategy = { observe(event: ServerEvent, session: RealtimeSession): void };

const strategies: Record<string, () => HistoryStrategy> = {
  audio: () => ({ observe() {} }),
  text: () => new TextHistory(),
};

export function historyStrategy(name: string | null): HistoryStrategy {
  const create = strategies[name ?? 'audio'];
  if (create === undefined) throw new Error(`Neznámá historie ${name} (${Object.keys(strategies).join(', ')})`);
  return create();
}
