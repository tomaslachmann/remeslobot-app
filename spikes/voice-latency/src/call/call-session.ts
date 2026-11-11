// Jeden hovor na WebSocketu od Vonage: zvuk → Deepgram → promluvy → výměny popořadě.
// Zapisuje interim i finální přepisy s časem, výměny a nástup zvuku Báry ve WebSocketu (pokud ho slyší).
import type WebSocket from 'ws';
import { AudioClock, frameDbfs } from '../audio/clock.ts';
import { UtteranceAssembler, type Utterance } from '../conversation/utterance.ts';
import type { Journal } from '../metrics/journal.ts';
import type { ReplyStrategy, Turn } from '../reply/reply.ts';
import type { SpeechOutput } from '../speech/speech.ts';
import { openDeepgram, type DeepgramResult, type DeepgramStream } from '../stt/deepgram.ts';
import { runExchange } from './exchange.ts';

export type SessionOptions = {
  socket: WebSocket;
  call: string | null;
  reply: ReplyStrategy;
  speech: SpeechOutput;
  journal: Journal;
};

/** Hlasitost, nad kterou rámec ve WebSocketu bereme jako nástup zvuku po odeslání odpovědi. */
const ONSET_DBFS = -40;
const ONSET_WINDOW_MS = 6_000;

export class CallSession {
  readonly #options: SessionOptions;
  readonly #clock = new AudioClock();
  readonly #assembler = new UtteranceAssembler();
  readonly #deepgram: DeepgramStream;
  readonly #history: Turn[] = [];
  #chain: Promise<void> = Promise.resolve();
  #exchanges = 0;
  #speakingFrom = 0;
  #speakingUntil = 0;
  #onsetWatch: { n: number; from: number } | null = null;

  constructor(options: SessionOptions) {
    this.#options = options;
    const { journal, call } = options;
    journal.write({ type: 'socket_open', call, mode: options.reply.name, speech: options.speech.name });
    this.#deepgram = openDeepgram({
      opened: (requestId) => journal.write({ type: 'deepgram_open', call, request_id: requestId }),
      failed: (reason) => journal.write({ type: 'deepgram_error', call, reason }),
      speechStarted: (timestamp) =>
        journal.write({ type: 'stt_speech_started', call, audio_at: timestamp, wall: this.#clock.wallAt(timestamp) }),
      utteranceEnd: (lastWordEnd) => {
        journal.write({ type: 'stt_utterance_end', call, last_word_end: lastWordEnd, wall: this.#clock.wallAt(lastWordEnd) });
        this.#utterance(this.#assembler.onUtteranceEnd());
      },
      result: (result) => this.#result(result),
    });
    options.socket.on('message', (data, isBinary) => {
      if (isBinary) this.#audio(data as Buffer);
      else journal.write({ type: 'socket_text', call, body: data.toString().slice(0, 500) });
    });
    options.socket.on('close', (code) => {
      this.#deepgram.close();
      journal.write({ type: 'socket_close', call, code, audio_seconds: this.#clock.seconds, exchanges: this.#exchanges });
    });
  }

  #audio(frame: Buffer): void {
    const now = Date.now();
    this.#clock.push(frame.length, now);
    this.#deepgram.send(frame);
    const watch = this.#onsetWatch;
    if (watch === null) return;
    if (now - watch.from > ONSET_WINDOW_MS) {
      this.#onsetWatch = null;
    } else if (frameDbfs(frame) > ONSET_DBFS) {
      this.#options.journal.write({ type: 'ws_onset', call: this.#options.call, n: watch.n, onset_at: now, sent_at: watch.from });
      this.#onsetWatch = null;
    }
  }

  #result(result: DeepgramResult): void {
    const alternative = result.channel.alternatives[0];
    if (alternative?.transcript) {
      const audioEnd = result.start + result.duration;
      this.#options.journal.write({
        type: 'stt',
        call: this.#options.call,
        kind: result.is_final ? 'final' : 'interim',
        speech_final: result.speech_final,
        audio_start: result.start,
        audio_end: audioEnd,
        audio_end_wall: this.#clock.wallAt(audioEnd),
        last_word_end_wall: this.#clock.wallAt(alternative.words.at(-1)?.end ?? audioEnd),
        confidence: alternative.confidence,
        text: alternative.transcript,
      });
    }
    this.#utterance(this.#assembler.onResult(result));
  }

  #utterance(utterance: Utterance | null): void {
    if (utterance === null) return;
    const speechStartAt = this.#clock.wallAt(utterance.firstWordStart);
    const speechEndAt = this.#clock.wallAt(utterance.lastWordEnd);
    // Promluva začala, zatímco (podle odhadu) mluví Bára: může to být její ozvěna, neodpovídá se na ni.
    if (speechStartAt !== null && speechStartAt >= this.#speakingFrom && speechStartAt < this.#speakingUntil) {
      this.#options.journal.write({ type: 'ignored_overlap', call: this.#options.call, heard: utterance.text, speech_start_at: speechStartAt });
      return;
    }
    const n = ++this.#exchanges;
    this.#chain = this.#chain.then(() => this.#exchange(n, utterance, speechStartAt, speechEndAt));
  }

  async #exchange(n: number, utterance: Utterance, speechStartAt: number | null, speechEndAt: number | null): Promise<void> {
    const { reply, speech, socket, call, journal } = this.#options;
    this.#history.push({ role: 'user', content: utterance.text });
    const outcome = await runExchange(
      {
        reply,
        speech,
        journal,
        context: { call, socket },
        firstSpeechSent: (at) => {
          this.#speakingFrom = at;
          this.#speakingUntil = Number.MAX_SAFE_INTEGER;
          this.#onsetWatch = { n, from: at };
        },
      },
      { n, utterance, speechStartAt, speechEndAt, history: [...this.#history] },
    );
    this.#speakingUntil = outcome.speakingUntil;
    if (outcome.replyText === null) this.#history.pop();
    else this.#history.push({ role: 'assistant', content: outcome.replyText });
  }
}
