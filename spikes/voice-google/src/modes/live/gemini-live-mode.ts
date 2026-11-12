// Režim W9 (`gemini`): Gemini Live (native audio) jako mozek i hlas, obdoba Realtime B1. Stejný prompt Báry
// (včetně Language and Pronunciation), profil podle čísla a mock nástroje přes function calling. Zvuk volajícího
// jde bez převzorkování (Live bere PCM 16 kHz), hlas Báry 24 → 16 kHz do Vonage. Skákání do řeči:
// `barge=own` = automatická detekce aktivity Live (`serverContent.interrupted`), `barge=mai` = navíc MAI ze s2s
// (zahodit frontu a do konce generace zahazovat zvuk; zrušit generaci Live API klientem neumí).
import { Resampler } from '../../../../voice-latency/src/audio/resample.ts';
import { realtimeBrainInstructions } from '../../../../voice-s2s/src/backend/prompt.ts';
import { greetingInstructions, profileInstructions } from '../../../../voice-s2s/src/callers/profile-prompt.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../../../voice-s2s/src/modes/mode.ts';
import { parseArguments, runTool, toolsFor } from '../../../../voice-s2s/src/tools/registry.ts';
import { gemini } from '../../config/gemini.ts';
import { audioParts, liveSetup, LiveSocket, type LiveMessage } from '../../gemini/live-socket.ts';
import { functionResponse, geminiTools } from '../../gemini/tools-format.ts';
import { usageCostUsd } from '../../gemini/usage.ts';

const NAME = 'gemini';
const LABEL = 'model';
const RETRIES = 3;
const RETRY_MS = 2_000;

function open(context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const model = context.option('model') ?? gemini.liveModel;
  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: NAME, ...data });
  const downsample = new Resampler(gemini.outputRate, 16_000);
  const instructions = `${realtimeBrainInstructions}${profileInstructions(context.profile)}`;
  let callerText = '';
  let baraText = '';
  let responding = false;
  let muted = false;

  const setup = liveSetup(model, gemini.voice, instructions, {
    tools: geminiTools(toolsFor(context.option('tools'))),
    realtimeInputConfig: { automaticActivityDetection: { silenceDurationMs: gemini.silenceMs } },
    inputAudioTranscription: {},
    outputAudioTranscription: {},
  });
  let ready = false;
  let closing = false;
  // Free Tier občas odmítne session hned po setupu (1011 „Resource has been exhausted“): zkusit znovu.
  const connect = (attempt: number): LiveSocket =>
    new LiveSocket(setup, {
      ready() {
        ready = true;
        log('gemini_open', { model, voice: gemini.voice, profile: context.profile !== null, instructions_chars: instructions.length, barge: context.option('barge') ?? 'own', attempt });
        // Pozdrav říká model (`greet=model`): pokyn jako text hned po setupu.
        if (context.option('greet') !== 'model') return;
        socket.send({ realtimeInput: { text: greetingInstructions(context.profile).trim() } });
        log('greeting_requested', { profile: context.profile !== null });
      },
      message: (message, at) => handle(message, at),
      closed(code, reason) {
        log('gemini_closed', { code, reason, attempt });
        if (!ready && !closing && code === 1011 && attempt < RETRIES) setTimeout(() => (socket = connect(attempt + 1)), RETRY_MS);
      },
      failed: (reason) => log('gemini_error', { reason }),
    });
  let socket = connect(1);

  function endTurn(reason: string): void {
    if (callerText.trim() !== '') log('transcript_in', { text: callerText.trim() });
    if (baraText.trim() !== '') log('transcript_out', { text: baraText.trim(), end: reason });
    callerText = '';
    baraText = '';
    responding = false;
    muted = false;
  }

  function toolCalls(calls: any[]): void {
    const functionResponses = calls.map((fn) => {
      const result = runTool(String(fn.name), parseArguments(fn.args), { call, journal, mode: NAME, hangUp: context.hangUp });
      return functionResponse(String(fn.id), String(fn.name), result);
    });
    socket.send({ toolResponse: { functionResponses } });
    log('tool_response', { calls: calls.map((fn) => fn.name) });
  }

  function handle(message: LiveMessage, at: number): void {
    const content = message.serverContent;
    if (message.usageMetadata !== undefined) log('gemini_usage', { model, usage: message.usageMetadata, cost_usd: usageCostUsd(message.usageMetadata, gemini.livePrices[model]) });
    if (message.toolCall?.functionCalls) toolCalls(message.toolCall.functionCalls);
    if (message.toolCallCancellation) log('tool_cancelled', { ids: message.toolCallCancellation.ids });
    if (message.goAway) log('gemini_go_away', { time_left: message.goAway.timeLeft });
    if (content === undefined) return;
    if (content.inputTranscription?.text) callerText += content.inputTranscription.text;
    if (content.outputTranscription?.text) baraText += content.outputTranscription.text;
    for (const pcm of audioParts(message)) {
      if (!responding) {
        responding = true;
        log('response_created', { first_audio: true });
      }
      if (!muted) outbound.enqueue(downsample.push(pcm), LABEL);
    }
    if (content.interrupted) {
      const droppedMs = outbound.flush('interrupted');
      log('barge_flush', { at, by: 'gemini', dropped_ms: droppedMs });
      endTurn('interrupted');
    }
    if (content.generationComplete) log('generation_complete', {});
    if (content.turnComplete) endTurn('turn_complete');
  }

  return {
    audio(frame) {
      socket.send({ realtimeInput: { audio: { data: frame.toString('base64'), mimeType: `audio/pcm;rate=${gemini.inputRate}` } } });
    },
    callerStarted() {},
    interrupt(at) {
      if (!outbound.playing && !responding) return;
      muted = responding;
      const droppedMs = outbound.flush('barge_detector');
      log('barge_flush', { at, by: 'detector', dropped_ms: droppedMs });
    },
    close() {
      closing = true;
      endTurn('close');
      socket.close();
    },
  };
}

export const geminiLiveMode: VoiceMode = { name: NAME, open };
