// Volby hovoru z answer_url (a dál z adresy WebSocketu): režim, syntéza, hlas, přepis, srovnání,
// nápověda slovníku, endpointing a přemosťovací fráze. Výchozí hodnoty z nastavení.
import { settings } from '../config/settings.ts';

export type CallOptions = {
  mode: string;
  speech: string;
  voice: string | null;
  stt: string;
  /** Další přepisy puštěné paralelně jen do deníku (`?compare=azure,openai`). */
  compare: string[];
  hints: boolean;
  endpointingMs: number;
  bridge: boolean;
};

const flag = (value: string | null) => value === '1' || value === 'true';

export function callOptions(params: URLSearchParams): CallOptions {
  const endpointing = Number(params.get('endpointing'));
  return {
    mode: params.get('mode') || settings.mode,
    speech: params.get('speech') || settings.speech,
    voice: params.get('voice') || null,
    stt: params.get('stt') || settings.stt,
    compare: (params.get('compare') ?? '').split(',').filter((name) => name !== ''),
    hints: flag(params.get('hints')),
    endpointingMs: Number.isFinite(endpointing) && endpointing > 0 ? endpointing : settings.endpointingMs,
    bridge: flag(params.get('bridge')),
  };
}

/** Volby zpátky do query (pro adresu WebSocketu v NCCO). */
export function optionsQuery(options: CallOptions): Record<string, string> {
  return {
    mode: options.mode,
    speech: options.speech,
    ...(options.voice ? { voice: options.voice } : {}),
    stt: options.stt,
    ...(options.compare.length > 0 ? { compare: options.compare.join(',') } : {}),
    ...(options.hints ? { hints: '1' } : {}),
    endpointing: String(options.endpointingMs),
    ...(options.bridge ? { bridge: '1' } : {}),
  };
}
