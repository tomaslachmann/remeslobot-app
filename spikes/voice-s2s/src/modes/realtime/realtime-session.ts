// Společné jádro režimů B (gpt-realtime): WebSocket /v1/realtime, převzorkování vstupu 16 → 24 kHz, server VAD,
// přepis volajícího (gpt-transcribe, cs). Hlas Báry a skákání do řeči dělá výstup podle `?tts=` (output/).
// Režimy brain a voice dodávají jen konfiguraci a reakce na události (RealtimeVariant).
import { Resampler } from '../../../../voice-latency/src/audio/resample.ts';
import { settings } from '../../config/settings.ts';
import { greetingInstructions, profileInstructions } from '../../callers/profile-prompt.ts';
import { openAiUrl, tracingAllowed } from '../../openai/host.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import type { CallContext, ModeSession, OptionOf } from '../mode.ts';
import { greetingGuard } from './greeting-guard.ts';
import { voiceOutput } from './output/output.ts';
import { responseEvents } from './response-events.ts';
import { stallGuard } from './stall-guard.ts';
import { turnDetection } from './turn-detection.ts';
import { realtimeCostUsd } from './usage.ts';

export type RealtimeSession = {
  send(event: { type: string; [key: string]: unknown }): string;
  log(type: string, data: Record<string, unknown>): void;
};

export type RealtimeVariant = {
  readonly name: string;
  /** Značka zvuku Báry v deníku (`model`, `verbatim`). */
  readonly label: string;
  /** Pole session v session.update kromě zvuku (instrukce, nástroje, turn_detection.create_response…). */
  session(): Record<string, unknown>;
  /** Automaticky odpovídat po konci řeči (brain) nebo ne (voice odpovídá až po Haiku). */
  readonly createResponse: boolean;
  transcribed?(text: string, itemId: string, at: number, session: RealtimeSession): void;
  spoken?(text: string, responseId: string, at: number, session: RealtimeSession): void;
  responseDone?(response: any, at: number, session: RealtimeSession): void;
  /** Každá událost Realtime ještě před zpracováním (např. správa historie). */
  observe?(event: ServerEvent, session: RealtimeSession): void;
};

const modelOf = (option: OptionOf) => option('model') ?? settings.realtime.model;

/** URL Realtime podle regionu a `?model=`. */
const realtimeUrl = (option: OptionOf): string => `${openAiUrl(option, settings.realtime.path)}?model=${encodeURIComponent(modelOf(option))}`;

export function openRealtime(variant: RealtimeVariant, context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const upsample = new Resampler(settings.vonageRate, settings.realtime.rate);
  let closing = false;

  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: variant.name, ...data });
  const model = modelOf(context.option);
  const own = variant.session();
  if (['sentence', 'repair'].includes(context.option('check') ?? '') && !['azure', 'gemini', 'vertex'].includes(context.option('tts') ?? '')) throw new Error('check=sentence requires external TTS');
  if (context.option('check') && variant.name !== 'brain') throw new Error('PoC sentence checks currently support mode=brain only');
  const evidence: unknown[] = [];
  const remember = (value: unknown) => { evidence.push(value); if (evidence.length > 100) evidence.shift(); };
  const output = voiceOutput(context.option('tts'), {
    outbound,
    checkContext: () => ({ instructions: own.instructions, profile: context.profile, evidence: [...evidence] }),
    label: variant.label,
    send: (event) => socket.send(event),
    log,
    option: context.option,
    spoken(text, responseId, itemId, at) {
      log('transcript_out', { text, response: responseId, item: itemId });
      variant.spoken?.(text, responseId, at, session);
    },
  });
  const greeting = context.option('greet') === 'model';
  const textOutput = (output.session.output_modalities as string[] | undefined)?.[0] === 'text';
  const instructions = `${String(own.instructions ?? '')}${output.instructions ?? ''}${profileInstructions(context.profile)}`;
  const socket: EventSocket = new EventSocket(realtimeUrl(context.option), { call, mode: variant.name }, {
    open() {
      const format = { type: 'audio/pcm', rate: settings.realtime.rate };
      socket.send({
        type: 'session.update',
        session: {
          type: 'realtime',
          ...output.session,
          audio: {
            ...(output.session.audio as Record<string, unknown> | undefined),
            input: {
              format,
              transcription: { model: settings.realtime.transcriptionModel, language: 'cs' },
              // Při pozdravu modelem s textovým výstupem přerušuje Báru náš výstup (greeting-guard), ne server.
              turn_detection: turnDetection(context.option('vad'), { createResponse: variant.createResponse, interruptResponse: !(greeting && textOutput) }),
            },
          },
          ...own,
          instructions,
          // Trace do Logs → Traces na platform.openai.com; skupina = náš call id, ať jde dohledat.
          tracing: settings.openAiStore && tracingAllowed(context.option) ? { workflow_name: 'remeslobot-spike-18', group_id: call, metadata: { mode: variant.name, model } } : null,
        },
      });
      // Pozdrav říká model (místo pevného `talk` ve Vonage): odpověď hned za session.update, bez čekání.
      if (greeting) {
        socket.send({ type: 'response.create', response: { instructions: `${instructions}${greetingInstructions(context.profile)}` } });
        log('greeting_requested', { profile: context.profile !== null });
      }
      log('openai_open', { profile: context.profile !== null, instructions_chars: instructions.length, region: context.option('region') ?? 'global', model, tts: context.option('tts') ?? 'realtime' });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });
  const session: RealtimeSession = { send: (event) => {
    if (event.type === 'conversation.item.create') remember(event.item);
    return socket.send(event);
  }, log };
  const acceptResponseEvent = responseEvents();
  const stall = stallGuard({ send: (event) => socket.send(event), log });
  const hello = greetingGuard({ enabled: greeting && textOutput, playing: () => outbound.playing, send: (event) => socket.send(event), interrupt: (at) => output.bargeIn(at), log });

  function handle(event: ServerEvent, at: number): void {
    if (!acceptResponseEvent(event)) {
      log('response_event_ignored', { event: event.type, response: event.response?.id });
      return;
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
      case 'conversation.item.input_audio_transcription.completed':
        remember({ role: 'caller', text: event.transcript });
        log('transcript_in', { text: event.transcript, item: event.item_id });
        variant.transcribed?.(String(event.transcript ?? ''), String(event.item_id), at, session);
        return;
      case 'response.created':
        log('response_created', { response: event.response?.id });
        return;
      case 'response.done':
        log('response_done', {
          response: event.response?.id,
          status: event.response?.status,
          status_details: event.response?.status_details,
          usage: event.response?.usage,
          cost_usd: realtimeCostUsd(model, event.response?.usage),
        });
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
    interrupt(at) {
      output.bargeIn(at);
    },
    close() {
      closing = true;
      stall.close();
      hello.close();
      socket.close();
      output.close?.();
    },
  };
}
