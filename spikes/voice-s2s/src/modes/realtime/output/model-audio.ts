// Výstup zvukem přímo z Realtime (24 kHz → 16 kHz do Vonage). Skákání do řeči podle dokumentace
// („Interruption and Truncation“): zahodit frontu a `conversation.item.truncate` na přehranou délku.
import { Resampler } from '../../../../../voice-latency/src/audio/resample.ts';
import { audioOutputSection } from '../../../backend/output-prompt.ts';
import { settings } from '../../../config/settings.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';

export function modelAudioOutput({ outbound, label, send, log, spoken }: OutputDeps): VoiceOutput {
  const downsample = new Resampler(settings.realtime.rate, settings.vonageRate);
  const itemAudioMs = new Map<string, number>();
  let currentItem: string | null = null;
  return {
    instructions: audioOutputSection,
    session: { output_modalities: ['audio'], audio: { output: { format: { type: 'audio/pcm', rate: settings.realtime.rate }, voice: settings.realtime.voice } } },
    handle(event, at) {
      if (event.type === 'response.output_audio.delta') {
        const pcm = downsample.push(Buffer.from(String(event.delta), 'base64'));
        currentItem = String(event.item_id);
        itemAudioMs.set(currentItem, (itemAudioMs.get(currentItem) ?? 0) + pcm.length / 32);
        outbound.enqueue(pcm, label);
        return true;
      }
      if (event.type === 'response.output_audio_transcript.done') {
        spoken(String(event.transcript ?? ''), String(event.response_id), String(event.item_id), at);
        return true;
      }
      return false;
    },
    bargeIn(at) {
      if (!outbound.playing || currentItem === null) return;
      const playedMs = itemAudioMs.get(currentItem) ?? 0;
      const droppedMs = outbound.flush('speech_started');
      const audioEndMs = Math.max(0, Math.round(playedMs - droppedMs));
      send({ type: 'conversation.item.truncate', item_id: currentItem, content_index: 0, audio_end_ms: audioEndMs });
      log('barge_flush', { at, item: currentItem, played_ms: audioEndMs, dropped_ms: droppedMs });
    },
  };
}
