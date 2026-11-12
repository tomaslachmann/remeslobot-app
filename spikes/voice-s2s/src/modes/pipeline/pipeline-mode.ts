// Režim pipeline (`?mode=pipeline&brain=luna|haiku|sonnet`): přepis OpenAI (Realtime transcription
// session, gpt-transcribe, server VAD) → mozek z registru (src/brains) se streamem textu → Azure TTS
// Vlasta po větách nebo streamem (`?azure=`). Stejný prompt Báry jako režim brain (včetně jazyka
// a výslovnosti), profil podle čísla a mock nástroje (`?tools=`). Skákání do řeči: zrušit mozek
// i syntézu a zahodit frontu.
import { Resampler } from '../../../../voice-latency/src/audio/resample.ts';
import { realtimeBrainInstructions, textOutputPreamble } from '../../backend/prompt.ts';
import { brainNamed } from '../../brains/brain.ts';
import { profileInstructions } from '../../callers/profile-prompt.ts';
import { settings } from '../../config/settings.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import { openAiUrl } from '../../openai/host.ts';
import { speechChannel, type SpeechWriter } from '../../speech/azure/speech-writer.ts';
import { toolsFor } from '../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../mode.ts';

const NAME = 'pipeline';
const LABEL = 'model';

function openPipeline(context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const upsample = new Resampler(settings.vonageRate, settings.realtime.rate);
  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: NAME, ...data });
  const channel = speechChannel(context.option('azure'), { enqueue: (pcm) => outbound.enqueue(pcm, LABEL), log });
  const brainName = context.option('brain') ?? 'haiku';
  const brain = brainNamed(brainName, {
    system: `${realtimeBrainInstructions}${textOutputPreamble}${profileInstructions(context.profile)}`,
    tools: toolsFor(context.option('tools')),
    effort: context.option('effort'),
    context: { call, journal, mode: NAME, hangUp: (reason) => context.hangUp(reason) },
  });
  let running: AbortController | null = null;
  let writers = new Map<number, SpeechWriter>();
  let closing = false;

  async function answer(text: string, item: string, heardAt: number): Promise<void> {
    running?.abort();
    const abort = (running = new AbortController());
    const roundWriters = (writers = new Map());
    const said: string[] = [];
    let firstTextAt: number | null = null;
    try {
      await brain.turn(
        text,
        {
          text(delta, round) {
            if (abort.signal.aborted) return;
            firstTextAt ??= Date.now();
            if (!roundWriters.has(round)) roundWriters.set(round, channel.begin(`${item}:${round}`));
            roundWriters.get(round)!.write(delta);
            said[round] = `${said[round] ?? ''}${delta}`;
          },
          roundDone(round) {
            roundWriters.get(round)?.end();
            if (said[round]) log('transcript_out', { text: said[round], response: `${item}:${round}`, item });
          },
        },
        abort.signal,
      );
    } catch (error) {
      if (!abort.signal.aborted) log('brain_error', { reason: (error as Error).message });
    } finally {
      log('brain_turn', { brain: brainName, model: brain.model, item, first_text_ms: firstTextAt && firstTextAt - heardAt, aborted: abort.signal.aborted });
      if (running === abort) running = null;
    }
  }

  function bargeIn(at: number): void {
    if (!outbound.playing && !channel.pending && running === null) return;
    running?.abort();
    running = null;
    writers.forEach((writer) => writer.cancel());
    writers = new Map();
    const droppedMs = outbound.flush('speech_started');
    log('barge_flush', { at, dropped_ms: droppedMs, tts_pending: channel.pending });
  }

  function handle(event: ServerEvent, at: number): void {
    switch (event.type) {
      case 'input_audio_buffer.speech_started':
        log('vad_start', { audio_start_ms: event.audio_start_ms, item: event.item_id });
        bargeIn(at);
        return;
      case 'input_audio_buffer.speech_stopped':
        log('vad_stop', { audio_end_ms: event.audio_end_ms, item: event.item_id });
        return;
      case 'conversation.item.input_audio_transcription.completed': {
        const text = String(event.transcript ?? '').trim();
        log('transcript_in', { text, item: event.item_id });
        if (text !== '') void answer(text, String(event.item_id), at);
        return;
      }
      case 'error':
        log('openai_error', { reason: JSON.stringify(event.error).slice(0, 300) });
        return;
    }
  }

  const socket: EventSocket = new EventSocket(`${openAiUrl(context.option, settings.realtime.path)}?intent=transcription`, { call, mode: NAME }, {
    open() {
      socket.send({
        type: 'session.update',
        session: {
          type: 'transcription',
          audio: {
            input: {
              format: { type: 'audio/pcm', rate: settings.realtime.rate },
              transcription: { model: settings.realtime.transcriptionModel, language: 'cs' },
              turn_detection: { type: 'server_vad', silence_duration_ms: settings.realtime.silenceMs },
            },
          },
        },
      });
      log('openai_open', { profile: context.profile !== null, brain: brainName, model: brain.model, effort: context.option('effort'), azure: context.option('azure') ?? 'sentence' });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });

  return {
    audio(frame) {
      if (!closing) socket.send({ type: 'input_audio_buffer.append', audio: upsample.push(frame).toString('base64') });
    },
    callerStarted() {},
    interrupt: (at) => bargeIn(at),
    close() {
      closing = true;
      running?.abort();
      socket.close();
      channel.close();
    },
  };
}

export const pipelineMode: VoiceMode = { name: NAME, open: openPipeline };
