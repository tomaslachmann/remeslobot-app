// Režim pipeline (`?mode=pipeline&brain=luna|haiku|sonnet&stt=gpt-transcribe|mai`): přepis (turns/) → mozek z registru (src/brains) se streamem textu → Azure TTS
// Vlasta po větách nebo streamem (`?azure=`). Stejný prompt Báry jako režim brain (včetně jazyka
// a výslovnosti), profil podle čísla a mock nástroje (`?tools=`). Skákání do řeči: zrušit mozek
// i syntézu a zahodit frontu.
import { realtimeBrainInstructions, textOutputPreamble } from '../../backend/prompt.ts';
import { brainNamed } from '../../brains/brain.ts';
import { profileInstructions } from '../../callers/profile-prompt.ts';
import { speechRate } from '../../speech/azure/rate.ts';
import { speechChannel, type SpeechWriter } from '../../speech/azure/speech-writer.ts';
import { toolsFor } from '../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../mode.ts';
import { turnSource } from './turns/turn-source.ts';

const NAME = 'pipeline';
const LABEL = 'model';

function openPipeline(context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: NAME, ...data });
  const channel = speechChannel(context.option('azure'), { enqueue: (pcm) => outbound.enqueue(pcm, LABEL), log, rate: speechRate(context.option('rate')) });
  const brainName = context.option('brain') ?? 'haiku';
  const brain = brainNamed(brainName, {
    system: `${realtimeBrainInstructions}${textOutputPreamble}${profileInstructions(context.profile)}`,
    tools: toolsFor(context.option('tools')),
    effort: context.option('effort'),
    context: { call, journal, mode: NAME, hangUp: (reason) => context.hangUp(reason) },
  });
  let running: AbortController | null = null;
  let writers = new Map<number, SpeechWriter>();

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

  const source = turnSource(context.option('stt'), context, {
    speechStarted: (at) => bargeIn(at),
    turn: (text, id, at) => void answer(text, id, at),
    log,
  });
  log('openai_open', { profile: context.profile !== null, brain: brainName, model: brain.model, effort: context.option('effort'), azure: context.option('azure') ?? 'sentence', rate: speechRate(context.option('rate')), stt: context.option('stt') ?? 'gpt-transcribe' });

  return {
    audio: (frame) => source.audio(frame),
    callerStarted() {},
    interrupt: (at) => bargeIn(at),
    close() {
      running?.abort();
      source.close();
      channel.close();
    },
  };
}

export const pipelineMode: VoiceMode = { name: NAME, open: openPipeline };
