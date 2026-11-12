// MAI-Transcribe-2-Streaming přes `azureStt` ze spikes/voice-latency ve worktree spike-18 (jen čtení; Speech SDK
// 1.53.0 je v jeho node_modules, do spiku se nic neinstaluje). Klíč a region AZURE_MAI_SPEECH_* čte jeho env.ts
// z apps/api/.env za běhu. Cesta jde přepsat VOICE_LATENCY_STT_DIR. Import je dynamický, aby typecheck spiku
// neprocházel cizí strom; rozhraní přepisu (TranscriberFactory) má tvar voice-latency/src/stt/transcriber.ts.
import { fileURLToPath } from 'node:url';

export type SttEvent = { kind: 'interim' | 'final'; text: string; start: number; end: number };
export type SttHandlers = {
  transcript(event: SttEvent): void;
  note(type: string, data: Record<string, unknown>): void;
  failed(reason: string): void;
};
export type SttStream = { send(audio: Buffer): void; close(): void };

const sttDir = process.env.VOICE_LATENCY_STT_DIR ?? fileURLToPath(new URL('../../../../../spike-18/spikes/voice-latency/src/stt/', import.meta.url));
const loaded = import(`${sttDir}azure/azure-stt.ts`) as Promise<{ azureStt(variant: Record<string, string>): { open(handlers: unknown, options: unknown): SttStream } }>;

/** Otevře MAI stream; zvuk před připojením se drží ve frontě. `endpointingMs` = ticho, po kterém přijde final. */
export function openMai(handlers: SttHandlers, endpointingMs: number): SttStream {
  const queued: Buffer[] = [];
  let stream: SttStream | null = null;
  let closed = false;
  loaded
    .then(({ azureStt }) => {
      if (closed) return;
      const factory = azureStt({ name: 'mai', key: 'AZURE_MAI_SPEECH_KEY', region: 'AZURE_MAI_SPEECH_REGION', model: 'mai-transcribe-2-streaming' });
      stream = factory.open({ ...handlers, utteranceEnd: () => undefined }, { hints: [], endpointingMs });
      queued.splice(0).forEach((audio) => stream!.send(audio));
    })
    .catch((error: Error) => handlers.failed(`MAI: ${error.message}`));
  return {
    send(audio) {
      if (stream !== null) stream.send(audio);
      else if (!closed) queued.push(audio);
    },
    close() {
      closed = true;
      stream?.close();
    },
  };
}
