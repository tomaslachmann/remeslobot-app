// `azure=stream`: delty textu jdou rovnou do input text streamu Azure (SpeechSynthesisRequest TextStream
// v JS SDK, preview). Na odpověď jeden syntetizér; další se drží otevřený předem (bez handshake).
// Odpovědi hrají v pořadí: zvuk pozdější odpovědi čeká v bufferu, dokud předchozí nedohraje do fronty.
// Zrušení (skákání do řeči) zavře syntetizér, zbytek zvuku se zahodí.
import { settings } from '../../config/settings.ts';
import { openStreamingSynthesizer, textStreamRequest } from './speech-sdk.ts';
import type { SpeechChannel, SpeechDeps, SpeechWriter } from './speech-writer.ts';

export function streamWriter({ enqueue, log, rate }: SpeechDeps): SpeechChannel {
  let warm: Promise<any> = openStreamingSynthesizer();
  let turn: Promise<void> = Promise.resolve();
  let pending = 0;
  const all = new Set<any>();

  function take(): Promise<any> {
    const ready = warm;
    warm = openStreamingSynthesizer();
    return ready;
  }

  return {
    begin(responseId): SpeechWriter {
      const request = textStreamRequest();
      // Tempo jde v požadavku SDK (SpeechSynthesisRequest.rate → `rate` v sekci input v2 WebSocketu).
      request.rate = rate;
      const buffered: Buffer[] = [];
      let live = false;
      let cancelled = false;
      let chars = 0;
      let firstWriteAt: number | null = null;
      let firstAudioAt: number | null = null;
      let synthesizer: any = null;
      let release = (): void => undefined;
      pending++;
      const previous = turn;
      const done = take()
        .then(
          (opened) =>
            new Promise<void>((resolve) => {
              // Zavřený syntetizér nemusí zavolat zpět: zrušení pustí řadu dál samo.
              release = resolve;
              synthesizer = opened;
              all.add(opened);
              if (cancelled) return resolve();
              opened.synthesizing = (_sender: unknown, event: any) => {
                firstAudioAt ??= Date.now();
                const pcm = Buffer.from(event.result.audioData);
                if (cancelled) return;
                if (live) enqueue(pcm, responseId);
                else buffered.push(pcm);
              };
              opened.speakAsync(request, () => resolve(), (error: string) => {
                if (!cancelled) log('tts_error', { reason: String(error).slice(0, 200) });
                resolve();
              });
            }),
        )
        .catch((error: Error) => log('tts_error', { reason: error.message }));
      // Na řadě: nejdřív dohraje předchozí odpověď, pak se pustí buffer a další zvuk jde rovnou.
      turn = previous.then(() => {
        live = true;
        if (!cancelled) {
          buffered.splice(0).forEach((pcm) => enqueue(pcm, responseId));
        }
        return done;
      }).finally(() => {
        pending--;
        all.delete(synthesizer);
        synthesizer?.close();
        const usd = (chars / 1e6) * settings.azureTts.usdPerMillionChars;
        log('tts', { provider: 'azure', azure: 'stream', rate, response: responseId, chars, first_byte_ms: firstAudioAt && firstWriteAt && firstAudioAt - firstWriteAt, aborted: cancelled, cost_usd: usd });
      });
      return {
        write(text) {
          if (cancelled || text === '' || request.inputStream.isClosed) return;
          firstWriteAt ??= Date.now();
          chars += text.length;
          request.inputStream.write(text);
        },
        end() {
          if (!request.inputStream.isClosed) request.inputStream.close();
        },
        cancel() {
          cancelled = true;
          if (!request.inputStream.isClosed) request.inputStream.close();
          synthesizer?.close();
          release();
        },
      };
    },
    get pending() {
      return pending > 0;
    },
    close() {
      void warm.then((synthesizer) => synthesizer.close()).catch(() => undefined);
      all.forEach((synthesizer) => synthesizer.close());
    },
  };
}
