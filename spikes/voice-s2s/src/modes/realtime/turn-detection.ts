// Detekce konce řeči volajícího v Realtime (`&vad=`): `server` (výchozí, ticho `silenceMs`), `semantic` a
// `semantic-low` (semantic_vad, model posuzuje, jestli volající větu dořekl; `low` nechá mluvit s pauzami).
// Varianty v registru. Docs: developers.openai.com/api/docs/guides/realtime-vad (eagerness auto|low|high).
import { settings } from '../../config/settings.ts';

export type TurnFlags = { createResponse: boolean; interruptResponse: boolean };

const semantic = (eagerness: string) => (flags: TurnFlags) => ({ type: 'semantic_vad', eagerness, create_response: flags.createResponse, interrupt_response: flags.interruptResponse });

const detections: Record<string, (flags: TurnFlags) => Record<string, unknown>> = {
  server: (flags) => ({ type: 'server_vad', silence_duration_ms: settings.realtime.silenceMs, create_response: flags.createResponse, interrupt_response: flags.interruptResponse }),
  semantic: semantic('auto'),
  'semantic-low': semantic('low'),
};

export function turnDetection(name: string | null, flags: TurnFlags): Record<string, unknown> {
  const create = detections[name ?? 'server'];
  if (create === undefined) throw new Error(`Neznámý vad ${name} (${Object.keys(detections).join(', ')})`);
  return create(flags);
}
