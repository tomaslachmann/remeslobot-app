// Registr přepisů: `deepgram` (výchozí), `azure`, `openai` (gpt-transcribe), `openai-live` (gpt-live-transcribe).
// Nový poskytovatel = modul a řádek tady.
import { azureStt } from './azure/azure-stt.ts';
import { deepgram } from './deepgram/deepgram.ts';
import { openaiStt } from './openai/openai-stt.ts';
import type { TranscriberFactory } from './transcriber.ts';

const factories: Record<string, TranscriberFactory> = {
  deepgram,
  azure: azureStt,
  openai: openaiStt('openai', 'gpt-transcribe'),
  'openai-live': openaiStt('openai-live', 'gpt-live-transcribe'),
};

export const transcriberNames = Object.keys(factories);

export function transcriber(name: string): TranscriberFactory {
  const factory = factories[name];
  if (factory === undefined) throw new Error(`Neznámý přepis: ${name} (${transcriberNames.join(', ')})`);
  return factory;
}
