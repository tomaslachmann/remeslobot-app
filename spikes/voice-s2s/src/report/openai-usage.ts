// Cena OpenAI části hovoru z lokálního logu provozu (data/openai-*.jsonl): skutečné usage z odpovědí
// OpenAI, ne odhad. Každý zdroj usage je jedna položka registru podle typu příchozí události.
import type { Row } from '../../../voice-latency/src/report/load.ts';
import { settings } from '../config/settings.ts';
import { responsesCostUsd } from '../modes/live/responses/cost.ts';
import { realtimeCostUsd } from '../modes/realtime/usage.ts';

type UsageSource = { readonly label: string; cost(body: any, model: string): number };

const liveSeconds = (body: any) => ((body.usage?.seconds ?? 0) / 60) * settings.live.usdPerMinute;

/** Kumulativní zdroje (GPT-Live po sekundách) se berou z poslední události, ostatní se sčítají. */
const cumulative: Record<string, UsageSource> = {
  'session.usage.updated': { label: 'GPT-Live', cost: liveSeconds },
  'session.closed': { label: 'GPT-Live', cost: liveSeconds },
};

const additive: Record<string, UsageSource> = {
  'response.done': { label: 'Realtime odpovědi', cost: (body, model) => realtimeCostUsd(model, body.response?.usage) ?? 0 },
  'response.event': {
    label: 'Responses backend',
    cost: (body) => (body.event?.response?.usage ? (responsesCostUsd(String(body.event.response.model ?? ''), body.event.response.usage) ?? 0) : 0),
  },
  // Mozek luna v pipeline: HTTP stream Responses, do logu jde výsledné response.completed.
  'response.completed': {
    label: 'Responses mozek',
    cost: (body) => responsesCostUsd(String(body.response?.model ?? ''), body.response?.usage) ?? 0,
  },
  'conversation.item.input_audio_transcription.completed': {
    label: 'přepis',
    cost: (body) => (body.usage?.type === 'duration' ? ((body.usage.seconds ?? 0) / 60) * settings.realtime.transcriptionUsdPerMinute : 0),
  },
};

export type OpenAiUsage = { usd: number; parts: Record<string, number> };

export function openAiUsage(traffic: readonly Row[]): OpenAiUsage | null {
  const incoming = traffic.filter((row) => row.dir === 'in');
  if (incoming.length === 0) return null;
  const url = traffic.find((row) => row.event === 'http' && row.dir === 'out')?.url ?? '';
  const model = new URL(url, 'wss://x').searchParams.get('model') ?? '';
  const parts: Record<string, number> = {};
  const add = (label: string, usd: number) => (parts[label] = (parts[label] ?? 0) + usd);
  for (const row of incoming) {
    const source = additive[row.event];
    if (source !== undefined) add(source.label, source.cost(row.body, model));
  }
  const last = incoming.filter((row) => cumulative[row.event] !== undefined).at(-1);
  if (last !== undefined) add(cumulative[last.event]!.label, cumulative[last.event]!.cost(last.body, model));
  // eu.api.openai.com: +10 % (pricing: modely vydané od 5. 3. 2026).
  const uplift = new URL(url, 'wss://x').hostname.startsWith('eu.') ? settings.euUplift : 1;
  for (const label of Object.keys(parts)) parts[label]! *= uplift;
  return { usd: Object.values(parts).reduce((sum, usd) => sum + usd, 0), parts };
}
