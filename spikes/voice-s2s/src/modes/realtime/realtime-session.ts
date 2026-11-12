// Společné jádro režimů B (gpt-realtime): WebSocket /v1/realtime, převzorkování 16 ↔ 24 kHz, server VAD,
// přepis volajícího (gpt-transcribe, cs), zvuk Báry do Vonage a skákání do řeči podle dokumentace
// („Interruption and Truncation“): na speech_started zahodit frontu, poslat conversation.item.truncate.
// Režimy brain a voice dodávají jen konfiguraci a reakce na události (RealtimeVariant).
import { Resampler } from '../../../../voice-latency/src/audio/resample.ts';
import { settings } from '../../config/settings.ts';
import { openAiUrl, tracingAllowed } from '../../openai/host.ts';
import { EventSocket, type ServerEvent } from '../../openai/event-socket.ts';
import type { CallContext, ModeSession } from '../mode.ts';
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
};

export function openRealtime(variant: RealtimeVariant, context: CallContext): ModeSession {
  const { call, journal, outbound } = context;
  const upsample = new Resampler(settings.vonageRate, settings.realtime.rate);
  const downsample = new Resampler(settings.realtime.rate, settings.vonageRate);
  const itemAudioMs = new Map<string, number>();
  let currentItem: string | null = null;
  let closing = false;

  const log = (type: string, data: Record<string, unknown>) => journal.write({ type, call, mode: variant.name, ...data });
  const model = context.option('model') ?? settings.realtime.model;
  const url = `${openAiUrl(context, settings.realtime.path)}?model=${encodeURIComponent(model)}`;
  const socket: EventSocket = new EventSocket(url, { call, mode: variant.name }, {
    open() {
      const format = { type: 'audio/pcm', rate: settings.realtime.rate };
      socket.send({
        type: 'session.update',
        session: {
          type: 'realtime',
          output_modalities: ['audio'],
          audio: {
            input: {
              format,
              transcription: { model: settings.realtime.transcriptionModel, language: 'cs' },
              turn_detection: {
                type: 'server_vad',
                silence_duration_ms: settings.realtime.silenceMs,
                create_response: variant.createResponse,
                interrupt_response: true,
              },
            },
            output: { format, voice: settings.realtime.voice },
          },
          ...variant.session(),
          // Trace do Logs → Traces na platform.openai.com; skupina = náš call id, ať jde dohledat.
          tracing: settings.openAiStore && tracingAllowed(context) ? { workflow_name: 'remeslobot-spike-18', group_id: call, metadata: { mode: variant.name, model } } : null,
        },
      });
      log('openai_open', { region: context.option('region') ?? 'global', model, voice: settings.realtime.voice });
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });
  const session: RealtimeSession = { send: (event) => socket.send(event), log };

  function bargeIn(at: number): void {
    if (!outbound.playing || currentItem === null) return;
    const playedMs = itemAudioMs.get(currentItem) ?? 0;
    const droppedMs = outbound.flush('speech_started');
    const audioEndMs = Math.max(0, Math.round(playedMs - droppedMs));
    socket.send({ type: 'conversation.item.truncate', item_id: currentItem, content_index: 0, audio_end_ms: audioEndMs });
    log('barge_flush', { at, item: currentItem, played_ms: audioEndMs, dropped_ms: droppedMs });
  }

  function handle(event: ServerEvent, at: number): void {
    switch (event.type) {
      case 'response.output_audio.delta': {
        const pcm = downsample.push(Buffer.from(String(event.delta), 'base64'));
        currentItem = String(event.item_id);
        itemAudioMs.set(currentItem, (itemAudioMs.get(currentItem) ?? 0) + pcm.length / 32);
        outbound.enqueue(pcm, variant.label);
        return;
      }
      case 'input_audio_buffer.speech_started':
        log('vad_start', { audio_start_ms: event.audio_start_ms, item: event.item_id });
        bargeIn(at);
        return;
      case 'input_audio_buffer.speech_stopped':
        log('vad_stop', { audio_end_ms: event.audio_end_ms, item: event.item_id });
        return;
      case 'conversation.item.input_audio_transcription.completed':
        log('transcript_in', { text: event.transcript, item: event.item_id });
        variant.transcribed?.(String(event.transcript ?? ''), String(event.item_id), at, session);
        return;
      case 'response.output_audio_transcript.done':
        log('transcript_out', { text: event.transcript, response: event.response_id, item: event.item_id });
        variant.spoken?.(String(event.transcript ?? ''), String(event.response_id), at, session);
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
    close() {
      closing = true;
      socket.close();
    },
  };
}
