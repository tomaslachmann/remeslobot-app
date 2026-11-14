import { gemini } from '../../../../../voice-google/src/config/gemini.ts';
import { trackedGeminiChannel } from '../../../speech/tracked-gemini-channel.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';
import { textSpeechOutput } from './text-speech.ts';

export function geminiTextOutput(deps: OutputDeps): VoiceOutput {
  const voice = {
    model: deps.option('gmodel') ?? gemini.tts.model,
    voice: deps.option('gvoice') ?? gemini.tts.voice,
    api: deps.option('gapi') ?? gemini.tts.api,
    split: deps.option('gsplit') ?? gemini.tts.split,
  };
  deps.log('gemini_tts', voice);
  return textSpeechOutput(deps, trackedGeminiChannel(voice, {
    enqueue: (pcm, responseId, segmentId) => deps.outbound.enqueue(pcm, deps.label, responseId, segmentId),
    segmentEnd: (responseId, segmentId) => deps.outbound.segmentEnd(responseId, segmentId, deps.label),
    log: deps.log,
  }));
}
