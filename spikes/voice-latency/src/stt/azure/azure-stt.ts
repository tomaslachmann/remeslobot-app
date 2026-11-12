// Přepis Azure Speech-to-Text cs-CZ přes Speech SDK (průběžné rozpoznávání z push streamu L16 16 kHz).
// recognizing = interim, recognized = konec promluvy (ticho delší než Speech_SegmentationSilenceTimeoutMs).
// Nápověda slovníku = phrase list (PhraseListGrammar). Offset a délka jsou v tikách po 100 ns.
// Stejná cesta slouží i pro MAI-Transcribe-2-Streaming: SDK ≥ 1.52 přepne model přes setModel (dokumentace
// mai-transcribe-2-streaming-speech-sdk). MAI potřebuje resource v regionu, kde model běží (Sweden Central…).
// Klíč a region se čtou z .env za běhu a nikam se nevypisují.
import * as sdk from 'microsoft-cognitiveservices-speech-sdk';
import { secret, type SecretName } from '../../config/env.ts';
import type { TranscriberFactory, TranscriptEvent } from '../transcriber.ts';

const TICKS_PER_SECOND = 10_000_000;

export type AzureSttVariant = {
  readonly name: string;
  readonly key: SecretName;
  readonly region: SecretName;
  /** Bez modelu jede výchozí model Azure Speech pro cs-CZ. */
  readonly model?: string;
  /** `PostRefinement` = post-stream refinement: druhý průchod nahradí jen final (dokumentace how-to-post-processing). */
  readonly postProcessing?: string;
};

export const azureStt = (variant: AzureSttVariant): TranscriberFactory => ({
  name: variant.name,
  open(handlers, options) {
    const config = sdk.SpeechConfig.fromSubscription(secret(variant.key), secret(variant.region));
    config.speechRecognitionLanguage = 'cs-CZ';
    if (variant.model !== undefined) config.setModel(variant.model);
    if (variant.postProcessing !== undefined) config.setProperty(sdk.PropertyId.SpeechServiceResponse_PostProcessingOption, variant.postProcessing);
    config.setProperty(sdk.PropertyId.Speech_SegmentationSilenceTimeoutMs, String(Math.max(100, options.endpointingMs)));
    const stream = sdk.AudioInputStream.createPushStream(sdk.AudioStreamFormat.getWaveFormatPCM(16_000, 16, 1));
    const recognizer = new sdk.SpeechRecognizer(config, sdk.AudioConfig.fromStreamInput(stream));
    if (options.hints.length > 0) {
      const phrases = sdk.PhraseListGrammar.fromRecognizer(recognizer);
      for (const hint of options.hints) phrases.addPhrase(hint);
    }

    const event = (result: sdk.SpeechRecognitionResult, kind: TranscriptEvent['kind']): TranscriptEvent => ({
      kind,
      text: result.text,
      start: result.offset / TICKS_PER_SECOND,
      end: (result.offset + result.duration) / TICKS_PER_SECOND,
      endOfUtterance: kind === 'final',
    });
    recognizer.recognizing = (_sender, args) => {
      if (args.result.text) handlers.transcript(event(args.result, 'interim'));
    };
    recognizer.recognized = (_sender, args) => {
      if (args.result.reason === sdk.ResultReason.RecognizedSpeech && args.result.text) handlers.transcript(event(args.result, 'final'));
    };
    recognizer.speechStartDetected = (_sender, args) => handlers.note('stt_speech_started', { audio_at: args.offset / TICKS_PER_SECOND });
    recognizer.sessionStarted = (_sender, args) => handlers.note('stt_open', { session: args.sessionId });
    recognizer.canceled = (_sender, args) => {
      if (args.reason === sdk.CancellationReason.Error) handlers.failed(`${variant.name} STT: ${args.errorCode} ${args.errorDetails.slice(0, 200)}`);
    };
    recognizer.startContinuousRecognitionAsync(undefined, (error) => handlers.failed(`${variant.name} STT start: ${error}`));

    return {
      send(audio) {
        stream.write(audio.buffer.slice(audio.byteOffset, audio.byteOffset + audio.byteLength) as ArrayBuffer);
      },
      close() {
        stream.close();
        recognizer.stopContinuousRecognitionAsync(
          () => recognizer.close(),
          () => recognizer.close(),
        );
      },
    };
  },
});
