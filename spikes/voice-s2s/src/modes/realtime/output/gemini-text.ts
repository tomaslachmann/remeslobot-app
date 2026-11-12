// Hybrid `tts=gemini`: text z Realtime čte Gemini TTS po větách (kanál ze spikes/voice-google, jen Gemini API).
// `&gmodel=` (TTS model), `&gvoice=` (hlas), `&gapi=` (`generate` | `interactions`), `&gsplit=` (`sentence` | `first`); výchozí v voice-google/src/config/gemini.ts.
import { gemini } from '../../../../../voice-google/src/config/gemini.ts';
import { geminiChannel } from '../../../../../voice-google/src/speech/gemini-channel.ts';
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
  return textSpeechOutput(deps, geminiChannel(voice, { enqueue: (pcm) => deps.outbound.enqueue(pcm, deps.label), log: deps.log }));
}
