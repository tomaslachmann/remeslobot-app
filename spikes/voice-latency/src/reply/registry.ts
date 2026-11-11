// Registr režimů odpovědi. Nový režim = nový modul a řádek tady.
import { echoReply } from './echo/echo-reply.ts';
import { modelReply } from './model/model-reply.ts';
import type { ReplyStrategy } from './reply.ts';

const strategies: Record<string, ReplyStrategy> = { echo: echoReply, model: modelReply };

export function replyStrategy(name: string): ReplyStrategy {
  const strategy = strategies[name];
  if (strategy === undefined) throw new Error(`Neznámý režim odpovědi: ${name} (${Object.keys(strategies).join(', ')})`);
  return strategy;
}
