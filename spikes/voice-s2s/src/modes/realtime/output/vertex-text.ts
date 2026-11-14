import { gemini } from '../../../../../voice-google/src/config/gemini.ts';
import { DEFAULT_REGION } from '../../../../../voice-google/src/gemini/tts/vertex.ts';
import { trackedGeminiChannel } from '../../../speech/tracked-gemini-channel.ts';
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
  return textSpeechOutput(deps, trackedGeminiChannel(voice, {
    enqueue: (pcm, responseId, segmentId) => deps.outbound.enqueue(pcm, deps.label, responseId, segmentId),
    segmentEnd: (responseId, segmentId) => deps.outbound.segmentEnd(responseId, segmentId, deps.label),
    log: deps.log,
  }));
}
