// Hlas Azure pro hovor z voleb answer_url: kanál (`&azure=`), tempo (`&rate=`) a ticho (`&silence=`).
// Společné pro hybrid `tts=azure` i pipeline.
import type { OptionOf } from '../../modes/mode.ts';
import { speechRate } from './rate.ts';
import { speechSilence } from './silence.ts';
import { speechChannel, type SpeechChannel, type SpeechDeps } from './speech-writer.ts';

export const azureVoice = (option: OptionOf, { enqueue, log }: Pick<SpeechDeps, 'enqueue' | 'log'>): SpeechChannel =>
  speechChannel(option('azure'), { enqueue, log, rate: speechRate(option('rate')), silence: speechSilence(option('silence')) });
