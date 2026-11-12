// `stt=gpt-transcribe`: Realtime transcription session (`?intent=transcription`), gpt-transcribe cs, server VAD.
// Zvuk 16 → 24 kHz. speech_started = začátek řeči, transcription.completed = tah.
import { Resampler } from '../../../../../voice-latency/src/audio/resample.ts';
import { settings } from '../../../config/settings.ts';
import { EventSocket, type ServerEvent } from '../../../openai/event-socket.ts';
import { openAiUrl } from '../../../openai/host.ts';
import type { CallContext } from '../../mode.ts';
import type { TurnHandlers, TurnSource } from './turn-source.ts';

export function gptTranscribeTurns(context: CallContext, { speechStarted, turn, log }: TurnHandlers): TurnSource {
  const upsample = new Resampler(settings.vonageRate, settings.realtime.rate);
  let closing = false;

  function handle(event: ServerEvent, at: number): void {
    switch (event.type) {
      case 'input_audio_buffer.speech_started':
        log('vad_start', { audio_start_ms: event.audio_start_ms, item: event.item_id });
        speechStarted(at);
        return;
      case 'input_audio_buffer.speech_stopped':
        log('vad_stop', { audio_end_ms: event.audio_end_ms, item: event.item_id });
        return;
      case 'conversation.item.input_audio_transcription.completed': {
        const text = String(event.transcript ?? '').trim();
        log('transcript_in', { text, item: event.item_id });
        if (text !== '') turn(text, String(event.item_id), at);
        return;
      }
      case 'error':
        log('openai_error', { reason: JSON.stringify(event.error).slice(0, 300) });
        return;
    }
  }

  const socket: EventSocket = new EventSocket(`${openAiUrl(context.option, settings.realtime.path)}?intent=transcription`, { call: context.call, mode: 'pipeline' }, {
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
    },
    event: (event, at) => handle(event, at),
    closed: (code, reason) => log('openai_closed', { code, reason }),
    failed: (reason) => log('openai_error', { reason }),
  });

  return {
    audio(frame) {
      if (!closing) socket.send({ type: 'input_audio_buffer.append', audio: upsample.push(frame).toString('base64') });
    },
    close() {
      closing = true;
      socket.close();
    },
  };
}
