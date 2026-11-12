// Hybrid `tts=azure`: text z Realtime čte Azure TTS (cs-CZ-VlastaNeural, raw 16 kHz) po větách nebo streamem
// (`?azure=`, speech-writer.ts) s tempem `?rate=` a tichem `?silence=`. Společná obsluha textového výstupu je v text-speech.ts.
import { azureVoice } from '../../../speech/azure/azure-voice.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';
import { textSpeechOutput } from './text-speech.ts';

export const azureTextOutput = (deps: OutputDeps): VoiceOutput =>
  textSpeechOutput(deps, azureVoice(deps.option, { enqueue: (pcm) => deps.outbound.enqueue(pcm, deps.label), log: deps.log }));
