// Hybrid `tts=azure`: text z Realtime čte Azure TTS (cs-CZ-VlastaNeural, raw 16 kHz) po větách nebo streamem
// (`?azure=`, speech-writer.ts) s tempem `?rate=`. Společná obsluha textového výstupu je v text-speech.ts.
import { speechRate } from '../../../speech/azure/rate.ts';
import { speechChannel } from '../../../speech/azure/speech-writer.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';
import { textSpeechOutput } from './text-speech.ts';

export const azureTextOutput = (deps: OutputDeps): VoiceOutput =>
  textSpeechOutput(deps, speechChannel(deps.option('azure'), { enqueue: (pcm) => deps.outbound.enqueue(pcm, deps.label), log: deps.log, rate: speechRate(deps.option('rate')) }));
