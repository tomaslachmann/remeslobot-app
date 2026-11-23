// Registr přepisů: `deepgram` (výchozí), `azure`, `azure-refined` (post-stream refinement), `mai` (MAI-Transcribe-2-Streaming, vlastní resource ve Sweden Central),
// `openai` (gpt-transcribe), `openai-live` (gpt-live-transcribe).
// Spike #109: `soniox` (stt-rt-v6), `speechmatics` (Enhanced), `fake` (bez sítě, jen zkouška nasucho).
// Nový poskytovatel = modul a řádek tady.
import { azureStt } from './azure/azure-stt.ts';
import { deepgram } from './deepgram/deepgram.ts';
import { fakeStt } from './fake/fake-stt.ts';
import { openaiStt } from './openai/openai-stt.ts';
import { sonioxStt } from './soniox/soniox-stt.ts';
import { speechmaticsStt } from './speechmatics/speechmatics-stt.ts';
import type { TranscriberFactory } from './transcriber.ts';

const factories: Record<string, TranscriberFactory> = {
  deepgram,
  azure: azureStt({ name: 'azure', key: 'AZURE_SPEECH_KEY', region: 'AZURE_SPEECH_REGION' }),
  'azure-refined': azureStt({ name: 'azure-refined', key: 'AZURE_SPEECH_KEY', region: 'AZURE_SPEECH_REGION', postProcessing: 'PostRefinement' }),
  mai: azureStt({ name: 'mai', key: 'AZURE_MAI_SPEECH_KEY', region: 'AZURE_MAI_SPEECH_REGION', model: 'mai-transcribe-2-streaming' }),
  openai: openaiStt('openai', 'gpt-transcribe'),
  'openai-live': openaiStt('openai-live', 'gpt-live-transcribe'),
  soniox: sonioxStt('soniox', 'stt-rt-v6'),
  speechmatics: speechmaticsStt('speechmatics', 'enhanced'),
  fake: fakeStt('fake'),
};

export const transcriberNames = Object.keys(factories);

export function transcriber(name: string): TranscriberFactory {
  const factory = factories[name];
  if (factory === undefined) throw new Error(`Neznámý přepis: ${name} (${transcriberNames.join(', ')})`);
  return factory;
}
