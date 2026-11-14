// Realtime text -> external TTS. An independent judge checks each sentence (check/); what happens with the
// voice on rejection is the check mode's business (check/modes/), what follows is the repair flow (check/repair-flow.ts).
// Repair never clears already-sent Vonage audio. Caller barge-in still clears immediately.
import { textOutputSection } from '../../../backend/output-prompt.ts';
import type { SpeechChannel, SpeechWriter } from '../../../speech/azure/speech-writer.ts';
import { checkModeNamed } from './check/modes/registry.ts';
import { repairFlow } from './check/repair-flow.ts';
import type { JudgeContext } from './judge-context.ts';
import { modelCheck } from './model-check.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';
import { checkedWriter, type CheckedSpeechWriter } from './sentence-check.ts';

const emptyContext = (responseId: string): JudgeContext => ({
  responseId, phase: 'conversation', instructions: '', profile: null,
  callerTurns: [], generatedAssistantTurns: [], toolResults: [],
});

type ResponseState = {
  id: string;
  turn: number;
  writer: SpeechWriter;
  checked: CheckedSpeechWriter | null;
  modelDone: boolean;
  checksDone: boolean;
  rejected: boolean;
  stopping: boolean;
  itemId: string | null;
};

export function textSpeechOutput(deps: OutputDeps, channel: SpeechChannel): VoiceOutput {
  const { outbound, send, log, spoken, option, checkContext, clearPendingResponseTags } = deps;
  const mode = checkModeNamed(option('check'));
  const check = mode === null ? null : modelCheck(option('region'));
  const responses = new Map<string, ResponseState>();
  const suppressed = new Set<string>();
  let activeResponse: string | null = null;
  let closed = false;
  // Šablona předání má být hotová dřív, než ji bude potřeba (předsyntetizovaná, #1045).
  if (mode !== null && deps.handoffPhrase) channel.warm?.([deps.handoffPhrase]);

  /** Pevná věta z kódu (úvodní věta, šablona předání): soudce ji neposuzuje, model ji nenapsal. */
  function say(text: string, id: string): void {
    if (channel.phrase !== undefined) channel.phrase(text, id);
    else {
      const writer = channel.begin(id);
      writer.write(text);
      writer.end();
    }
    spoken(text, id, id, Date.now());
  }

  const flow = repairFlow({
    send, log, say,
    idle: () => !closed && activeResponse === null,
    instructions: () => deps.instructions?.() ?? '',
    ...(deps.tagNextResponse === undefined ? {} : { tagNextResponse: deps.tagNextResponse }),
    handoffPhrase: deps.handoffPhrase ?? null,
    ...(deps.handOff === undefined ? {} : { handOff: deps.handOff }),
  });

  function cleanup(state: ResponseState): void {
    if (!state.modelDone || !state.checksDone || state.stopping) return;
    responses.delete(state.id);
  }

  function onRejected(id: string, data: Record<string, unknown>): void {
    const state = responses.get(id);
    if (mode === null || state === undefined || state.rejected || state.turn !== flow.turn || closed) return;
    if (data.allowed !== false) return;
    state.rejected = true;
    state.stopping = true;
    suppressed.add(id);
    if (state.itemId) flow.forget(state.itemId);
    if (activeResponse === id) send({ type: 'response.cancel', response_id: id });

    const rejected = {
      responseId: id, turn: state.turn, phase: checkContext?.(id).phase ?? 'conversation',
      sentence: String(data.sentence ?? ''), reason: String(data.reason ?? 'unknown'),
    };
    void mode.stop({
      responseId: id, outbound,
      ttsPending: channel.pendingFor?.(id) ?? channel.pending,
      cancelSpeech: () => state.writer.cancel(),
    }).then((stop) => {
      state.stopping = false;
      log('correction_stop', { response: id, check: mode.name, reason: rejected.reason, boundary: stop.boundary, audio_started: stop.audible, dropped_ms: stop.droppedMs });
      if (!closed) flow.rejected(rejected, stop);
      cleanup(state);
      flow.settle();
    }).catch((error: Error) => {
      state.stopping = false;
      state.writer.cancel();
      log('repair_boundary_failed', { response: id, reason: error.message });
      cleanup(state);
    });
  }

  function writerFor(id: string): ResponseState {
    const existing = responses.get(id);
    if (existing) return existing;
    const raw = channel.begin(id);
    const state: ResponseState = {
      id, turn: flow.turn, writer: raw, checked: null, modelDone: false,
      checksDone: mode === null, rejected: false, stopping: false, itemId: null,
    };
    responses.set(id, state);
    if (mode !== null && check !== null) {
      const checked = checkedWriter(raw, check,
        (data) => {
          log('sentence_check', { response: id, check: mode.name, phase: checkContext?.(id).phase ?? 'conversation', ...data });
          if (data.allowed === false) onRejected(id, data);
        },
        (text) => { spoken(text, id, state.itemId ?? id, Date.now()); },
        mode.speaksAhead,
        () => checkContext?.(id) ?? emptyContext(id),
      );
      state.writer = checked;
      state.checked = checked;
      void checked.settled.then(() => {
        state.checksDone = true;
        cleanup(state);
      });
    }
    return state;
  }

  return {
    session: { output_modalities: ['text'] },
    instructions: textOutputSection(option('prompt')),
    say,
    busy: () => !closed && (responses.size > 0 || channel.pending),
    handle(event, at) {
      switch (event.type) {
        case 'response.created': {
          activeResponse = String(event.response?.id ?? '');
          // Po předání hovoru už mozek nemluví: odpověď se zruší a nevysloví.
          if (flow.silenced) {
            suppressed.add(activeResponse);
            send({ type: 'response.cancel', response_id: activeResponse });
          }
          return false;
        }
        case 'response.done': {
          const id = String(event.response?.id ?? '');
          if (activeResponse === id) activeResponse = null;
          const state = responses.get(id);
          if (state !== undefined) {
            state.modelDone = true;
            if (event.response?.status !== 'completed' && !state.rejected) state.writer.cancel();
            else if (!state.rejected) state.writer.end();
            if (mode === null) state.checksDone = true;
            cleanup(state);
          }
          flow.settle();
          return suppressed.has(id);
        }
        case 'response.output_text.delta': {
          const id = String(event.response_id ?? '');
          if (suppressed.has(id)) return true;
          const state = writerFor(id);
          if (typeof event.item_id === 'string') state.itemId ??= event.item_id;
          state.writer.write(String(event.delta ?? ''));
          return true;
        }
        case 'response.output_text.done': {
          const id = String(event.response_id ?? '');
          if (suppressed.has(id)) {
            const state = responses.get(id);
            if (state !== undefined && typeof event.item_id === 'string') {
              state.itemId = event.item_id;
              if (state.rejected) flow.forget(event.item_id);
            }
            return true;
          }
          const state = writerFor(id);
          state.itemId = String(event.item_id ?? '');
          state.writer.end();
          // In unchecked mode this is generated text, not confirmed playback.
          if (mode === null) spoken(String(event.text ?? ''), id, state.itemId, at);
          return true;
        }
        default:
          return false;
      }
    },
    bargeIn(at) {
      flow.bargeIn();
      clearPendingResponseTags?.();
      const oldActive = activeResponse;
      for (const state of responses.values()) {
        suppressed.add(state.id);
        state.writer.cancel();
      }
      responses.clear();
      // Caller speech has priority: this is the only case that clears Vonage immediately.
      const droppedMs = outbound.flush('speech_started');
      if (oldActive !== null) send({ type: 'response.cancel', response_id: oldActive });
      log('barge_flush', { at, response: oldActive, dropped_ms: droppedMs, tts_pending: channel.pending });
    },
    close() {
      closed = true;
      flow.close();
      clearPendingResponseTags?.();
      for (const state of responses.values()) state.writer.cancel();
      responses.clear();
      channel.close();
    },
  };
}
