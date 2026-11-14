// Realtime core: session, profile, audio IO, judge evidence, response lifecycle.
import { Resampler } from '../../../../voice-latency/src/audio/resample.ts';
import { settings } from '../../config/settings.ts';
import { profileInstructions } from '../../callers/profile-prompt.ts';
import { openAiUrl, tracingAllowed } from '../../openai/host.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import type { CallContext, ModeSession, OptionOf } from '../mode.ts';
import { greetingGuard } from './greeting-guard.ts';
import { greetingNamed } from './greeting/greeting.ts';
import { voiceOutput } from './output/output.ts';
import type { JudgeContext, ResponsePhase, ToolEvidence } from './output/judge-context.ts';
import { responseEvents } from './response-events.ts';
import { stallGuard } from './stall-guard.ts';
import { turnDetection } from './turn-detection.ts';
import { realtimeCostUsd } from './usage.ts';

export type RealtimeSession = {
  send(event: { type: string; [key: string]: unknown }): string;
  log(type: string, data: Record<string, unknown>): void;
  recordTool?(evidence: ToolEvidence): void;
};

export type RealtimeVariant = {
  readonly name: string;
  readonly label: string;
  session(): Record<string, unknown>;
  readonly createResponse: boolean;
  transcribed?(text: string, itemId: string, at: number, session: RealtimeSession): void;
  spoken?(text: string, responseId: string, at: number, session: RealtimeSession): void;
  responseDone?(response: any, at: number, session: RealtimeSession): void;
  observe?(event: ServerEvent, session: RealtimeSession): void;
  /** Pevné věty z kódu: úvodní věta (`greet=code`) a šablona předání po druhém zamítnutí kontrolou. */
  phrases?(): { opening: string | null; handoff: string | null };
  /** Předání hovoru po šabloně: vzkaz řemeslníkovi a zavěšení. */
  handOff?(): void;
};

const modelOf = (option: OptionOf) => option('model') ?? settings.realtime.model;
const realtimeUrl = (option: OptionOf): string =>
  `${openAiUrl(option, settings.realtime.path)}?model=${encodeURIComponent(modelOf(option))}`;

type ResponseTag = { phase: ResponsePhase; instructions: string };

export function openRealtime(variant: RealtimeVariant, context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const upsample = new Resampler(settings.vonageRate, settings.realtime.rate);
  let closing = false;
  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: variant.name, ...data });
  const model = modelOf(context.option);
  const own = variant.session();
  const checkMode = context.option('check');
  const tts = context.option('tts');
  if (['sentence', 'repair'].includes(checkMode ?? '') && !['azure', 'gemini', 'vertex'].includes(tts ?? '')) {
    throw new Error('check requires external TTS');
  }
  if (checkMode && variant.name !== 'brain') throw new Error('PoC checks support mode=brain only');
  // Azure's existing writer does not tag completed PCM segments; blocking checks still work.
  if (checkMode === 'repair' && tts === 'azure') {
    throw new Error('check=repair with natural segment stop currently supports tts=vertex|gemini only');
  }

  const callerTurns: string[] = [];
  const generatedAssistantTurns: string[] = [];
  const toolResults: ToolEvidence[] = [];
  const responseTags: ResponseTag[] = [];
  const responseTagsById = new Map<string, ResponseTag>();
  const instructions = `${String(own.instructions ?? '')}${profileInstructions(context.profile)}`;
  const greet = greetingNamed(context.option('greet'));
  const greeting = greet.byModel;
  const phrases = variant.phrases?.() ?? { opening: null, handoff: null };
  // Output instructions must also be included in the judge's effective prompt.
  let effectiveInstructions = instructions;

  const rememberLimited = <T>(target: T[], value: T, limit = 100): void => {
    target.push(value);
    if (target.length > limit) target.shift();
  };
  const tagNextResponse = (phase: ResponsePhase, fullInstructions: string): void => {
    responseTags.push({ phase, instructions: fullInstructions });
  };

  const output = voiceOutput(tts, {
    outbound,
    label: variant.label,
    send: (event) => socket.send(event),
    log,
    option: context.option,
    tagNextResponse,
    clearPendingResponseTags: () => { responseTags.length = 0; },
    instructions: () => effectiveInstructions,
    handoffPhrase: phrases.handoff,
    handOff: () => variant.handOff?.(),
    checkContext: (responseId): JudgeContext => {
      const tag = responseTagsById.get(responseId);
      return {
        responseId,
        phase: tag?.phase ?? 'conversation',
        instructions: tag?.instructions ?? effectiveInstructions,
        profile: context.profile,
        callerTurns: [...callerTurns],
        generatedAssistantTurns: [...generatedAssistantTurns],
        toolResults: structuredClone(toolResults),
      };
    },
    spoken(text, responseId, itemId, at) {
      // Text validated by judge is NOT necessarily audio delivered to a caller.
      log('text_validated', { text, response: responseId, item: itemId });
      variant.spoken?.(text, responseId, at, session);
    },
  });
  effectiveInstructions = `${String(own.instructions ?? '')}${output.instructions ?? ''}${profileInstructions(context.profile)}`;
  const textOutput = (output.session.output_modalities as string[] | undefined)?.[0] === 'text';

  const socket = new EventSocket(realtimeUrl(context.option), { call, mode: variant.name }, {
    open() {
      const format = { type: 'audio/pcm', rate: settings.realtime.rate };
      socket.send({
        type: 'session.update',
        session: {
          type: 'realtime', ...output.session,
          audio: {
            ...(output.session.audio as Record<string, unknown> | undefined),
            input: {
              format,
              transcription: { model: settings.realtime.transcriptionModel, language: 'cs' },
              turn_detection: turnDetection(context.option('vad'), {
                createResponse: variant.createResponse,
                interruptResponse: !(greeting && textOutput),
              }),
            },
          },
          ...own,
          instructions: effectiveInstructions,
          tracing: settings.openAiStore && tracingAllowed(context.option)
            ? { workflow_name: 'remeslobot-spike-18', group_id: call, metadata: { mode: variant.name, model } }
            : null,
        },
      });
      greet.start({
        send: (event) => socket.send(event), log, instructions: effectiveInstructions, profile: context.profile,
        opening: phrases.opening ?? settings.greeting, tagNextResponse, say: output.say ?? null,
      });
      log('openai_open', { profile: context.profile !== null, instructions_chars: effectiveInstructions.length,
        region: context.option('region') ?? 'global', model, tts: tts ?? 'realtime' });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });

  const session: RealtimeSession = {
    send(event) { return socket.send(event); },
    log,
    recordTool(evidence) { rememberLimited(toolResults, structuredClone(evidence)); },
  };
  const acceptResponseEvent = responseEvents();
  const stall = stallGuard({ send: (event) => socket.send(event), log });
  const hello = greetingGuard({ enabled: greet.protectsOpening && textOutput, byModel: greet.byModel,
    // Úvodní věta trvá i ve chvíli, kdy se teprve syntetizuje nebo čeká na připojení hovoru.
    playing: () => outbound.playing || (output.busy?.() ?? false),
    send: (event) => socket.send(event), interrupt: (at) => output.bargeIn(at), log });

  function handle(event: ServerEvent, at: number): void {
    if (!acceptResponseEvent(event)) {
      log('response_event_ignored', { event: event.type, response: event.response?.id });
      return;
    }
    if (event.type === 'response.created') {
      const id = String(event.response?.id ?? '');
      const tag = responseTags.shift() ?? { phase: 'conversation' as const, instructions: effectiveInstructions };
      responseTagsById.set(id, tag);
      log('response_phase', { response: id, phase: tag.phase });
    }
    if (event.type === 'response.output_text.done' && typeof event.text === 'string') {
      rememberLimited(generatedAssistantTurns, event.text);
      log('text_generated', { response: event.response_id, item: event.item_id, chars: event.text.length });
    }
    variant.observe?.(event, session);
    stall.observe(event);
    const deferred = hello.observe(event, at);
    if (output.handle(event, at)) return;
    switch (event.type) {
      case 'input_audio_buffer.speech_started':
        log('vad_start', { audio_start_ms: event.audio_start_ms, item: event.item_id, greeting_overlap: deferred });
        if (!deferred) output.bargeIn(at);
        return;
      case 'input_audio_buffer.speech_stopped':
        log('vad_stop', { audio_end_ms: event.audio_end_ms, item: event.item_id });
        return;
      case 'conversation.item.input_audio_transcription.completed': {
        const text = String(event.transcript ?? '');
        rememberLimited(callerTurns, text);
        log('transcript_in', { text, item: event.item_id });
        variant.transcribed?.(text, String(event.item_id), at, session);
        return;
      }
      case 'response.created':
        log('response_created', { response: event.response?.id });
        return;
      case 'response.done':
        log('response_done', { response: event.response?.id, status: event.response?.status,
          status_details: event.response?.status_details, usage: event.response?.usage,
          cost_usd: realtimeCostUsd(model, event.response?.usage) });
        variant.responseDone?.(event.response, at, session);
        return;
      case 'response.output_audio.done':
      case 'response.content_part.added':
      case 'response.content_part.done':
      case 'response.output_audio_transcript.delta':
      case 'response.output_text.delta':
      case 'conversation.item.input_audio_transcription.delta':
      case 'rate_limits.updated':
        return;
      default:
        log('openai_event', { event: JSON.stringify(event).slice(0, 600) });
    }
  }

  return {
    audio(frame) {
      if (!closing) socket.send({ type: 'input_audio_buffer.append', audio: upsample.push(frame).toString('base64') });
    },
    callerStarted() {},
    interrupt(at) { output.bargeIn(at); },
    speaking: () => output.busy?.() ?? false,
    close() {
      closing = true;
      stall.close();
      hello.close();
      socket.close();
      output.close?.();
    },
  };
}
