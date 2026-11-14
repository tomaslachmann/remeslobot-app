// Realtime text -> external TTS. Judge checks each sentence independently.
// Repair never clears already-sent Vonage audio: it finishes the current TTS
// segment first. Caller barge-in still clears immediately.
import { checkedWriter, type CheckedSpeechWriter } from './sentence-check.ts';
import { modelCheck } from './model-check.ts';
import { textOutputSection } from '../../../backend/output-prompt.ts';
import type { SpeechChannel, SpeechWriter } from '../../../speech/azure/speech-writer.ts';
import type { JudgeContext } from './judge-context.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';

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
type RepairRequest = {
  sourceId: string;
  turn: number;
  sentence: string;
  reason: string;
  wasPossiblyAudible: boolean;
};

export function textSpeechOutput(
  { outbound, send, log, spoken, option, checkContext, tagNextResponse, clearPendingResponseTags }: OutputDeps,
  channel: SpeechChannel,
): VoiceOutput {
  const optimistic = option('check') === 'repair';
  const guarded = option('check') === 'sentence' || optimistic;
  const check = guarded ? modelCheck(option('region')) : null;
  const responses = new Map<string, ResponseState>();
  const suppressed = new Set<string>();
  const pendingDeletes = new Set<string>();
  let activeResponse: string | null = null;
  let turn = 0;
  let repairsThisTurn = 0;
  let pendingRepair: RepairRequest | null = null;
  let closed = false;

  function cleanup(state: ResponseState): void {
    if (!state.modelDone || !state.checksDone || state.stopping) return;
    responses.delete(state.id);
  }

  function drainDeletes(): void {
    if (closed || activeResponse !== null) return;
    for (const itemId of pendingDeletes) {
      pendingDeletes.delete(itemId);
      send({ type: 'conversation.item.delete', item_id: itemId });
      log('rejected_history_item_deleted', { item: itemId });
    }
  }

  function maybeRepair(): void {
    if (closed || activeResponse !== null) return;
    drainDeletes();
    const pending = pendingRepair;
    if (pending === null || pending.turn !== turn) return;
    pendingRepair = null;
    if (repairsThisTurn >= 1) return;
    repairsThisTurn++;
    const instruction = pending.wasPossiblyAudible
      ? `Předchozí odpověď mohla být slyšet. Přirozeně upřesni nepodloženou informaci: ${pending.sentence}. Důvod: ${pending.reason}. Nepřidávej nic neověřeného, neslibuj hotový úkon. Krátce pokračuj bez vysvětlování kontroly.`
      : `Předchozí text nebyl volajícímu přehrán. Bez omluvy řekni správnou odpověď místo: ${pending.sentence}. Důvod: ${pending.reason}. Nepřidávej nic neověřeného.`;
    tagNextResponse?.('repair', instruction);
    send({ type: 'response.create', response: { instructions: instruction } });
    log('correction_requested', { source_response: pending.sourceId, audible: pending.wasPossiblyAudible, reason: pending.reason });
  }

  function onRejected(id: string, data: Record<string, unknown>): void {
    const state = responses.get(id);
    if (state === undefined || state.rejected || state.turn !== turn || closed) return;
    if (data.allowed !== false) return;
    state.rejected = true;
    suppressed.add(id);
    if (state.itemId) pendingDeletes.add(state.itemId);
    if (activeResponse === id) send({ type: 'response.cancel', response_id: id });

    if (!optimistic) {
      // Blocking mode never sent the rejected sentence to TTS.
      // Already-approved earlier sentences are allowed to finish.
      log('sentence_rejected_before_tts', { response: id, reason: data.reason });
      drainDeletes();
      return;
    }

    state.stopping = true;
    const reason = String(data.reason ?? 'unknown');
    const sentence = String(data.sentence ?? '');
    const generation = state.turn;
    const ttsPending = channel.pendingFor?.(id) ?? channel.pending;
    void outbound.stopAtSegmentEnd(id, ttsPending).then((stop) => {
      // Cancelling the writer after the boundary prevents unfinished TTS segments
      // from emitting more PCM. It must not happen BEFORE the current word finishes.
      state.writer.cancel();
      state.stopping = false;
      log('correction_stop', {
        response: id, reason, boundary: stop.boundary,
        audio_started: stop.audioStarted, dropped_ms: stop.droppedMs,
      });
      if (closed || generation !== turn || stop.boundary === 'interrupted') {
        cleanup(state);
        return;
      }
      // Judge timeout is not evidence of an incorrect factual statement.
      if (reason !== 'check_failed' && reason !== 'buffer_limit' && repairsThisTurn < 1) {
        pendingRepair = { sourceId: id, turn: generation, sentence, reason, wasPossiblyAudible: stop.audioStarted };
      }
      cleanup(state);
      maybeRepair();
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
      id, turn, writer: raw, checked: null, modelDone: false,
      checksDone: !guarded, rejected: false, stopping: false, itemId: null,
    };
    responses.set(id, state);
    if (check !== null) {
      const checked = checkedWriter(raw, check,
        (data) => {
          log('sentence_check', { response: id, phase: checkContext?.(id).phase ?? 'conversation', ...data });
          if (data.allowed === false) onRejected(id, data);
        },
        (text) => { spoken(text, id, state.itemId ?? id, Date.now()); },
        optimistic,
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
    handle(event, at) {
      switch (event.type) {
        case 'response.created':
          activeResponse = String(event.response?.id ?? '');
          return false;
        case 'response.done': {
          const id = String(event.response?.id ?? '');
          if (activeResponse === id) activeResponse = null;
          const state = responses.get(id);
          if (state !== undefined) {
            state.modelDone = true;
            if (event.response?.status !== 'completed' && !state.rejected) state.writer.cancel();
            else if (!state.rejected) state.writer.end();
            if (!guarded) state.checksDone = true;
            cleanup(state);
          }
          maybeRepair();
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
              if (state.rejected) pendingDeletes.add(event.item_id);
            }
            return true;
          }
          const state = writerFor(id);
          state.itemId = String(event.item_id ?? '');
          state.writer.end();
          // In unchecked mode this is generated text, not confirmed playback.
          if (!guarded) spoken(String(event.text ?? ''), id, state.itemId, at);
          return true;
        }
        default:
          return false;
      }
    },
    bargeIn(at) {
      turn++;
      pendingRepair = null;
      repairsThisTurn = 0;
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
      turn++;
      pendingRepair = null;
      clearPendingResponseTags?.();
      pendingDeletes.clear();
      for (const state of responses.values()) state.writer.cancel();
      responses.clear();
      channel.close();
    },
  };
}
