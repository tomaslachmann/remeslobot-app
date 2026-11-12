// Hybrid `tts=vertex`: text z Realtime čte Gemini TTS přes Agent Platform (Vertex AI) po větách, tentýž kanál jako
// `tts=gemini` (voice-google), jen api `vertex` (Bearer servisního účtu, regionální host). `&vregion=` (`eu` výchozí,
// data v EU | `global`), `&gmodel=` (výchozí Lite), `&gvoice=`, `&gsplit=` (`sentence` | `first`).
import { gemini } from '../../../../../voice-google/src/config/gemini.ts';
import { DEFAULT_REGION } from '../../../../../voice-google/src/gemini/tts/vertex.ts';
import { geminiChannel } from '../../../../../voice-google/src/speech/gemini-channel.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';
import { textSpeechOutput } from './text-speech.ts';

export function vertexTextOutput(deps: OutputDeps): VoiceOutput {
  const voice = {
    model: deps.option('gmodel') ?? gemini.tts.model,
    voice: deps.option('gvoice') ?? gemini.tts.voice,
    api: 'vertex',
    split: deps.option('gsplit') ?? gemini.tts.split,
    region: deps.option('vregion') ?? DEFAULT_REGION,
    provider: 'vertex',
  };
  deps.log('vertex_tts', voice);
  return textSpeechOutput(deps, geminiChannel(voice, { enqueue: (pcm) => deps.outbound.enqueue(pcm, deps.label), log: deps.log }));
}
