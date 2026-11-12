// `stt=mai`: MAI-Transcribe-2-Streaming (src/stt/mai.ts). První interim promluvy = začátek řeči (skákání
// do řeči), final = tah. MAI dělí řeč i na „ehm“, takže krátký final může přijít uprostřed věty.
import { settings } from '../../../config/settings.ts';
import { openMai } from '../../../stt/mai.ts';
import type { CallContext } from '../../mode.ts';
import type { TurnHandlers, TurnSource } from './turn-source.ts';

export function maiTurns(_context: CallContext, { speechStarted, turn, log }: TurnHandlers): TurnSource {
  let inUtterance = false;
  let count = 0;
  const stream = openMai(
    {
      transcript(event) {
        const at = Date.now();
        if (event.kind === 'interim') {
          if (!inUtterance) {
            inUtterance = true;
            log('vad_start', { source: 'mai', text: event.text });
            speechStarted(at);
          }
          return;
        }
        inUtterance = false;
        const id = `mai_${++count}`;
        log('vad_stop', { source: 'mai', item: id, audio_end_ms: Math.round(event.end * 1000) });
        log('transcript_in', { text: event.text, item: id, source: 'mai' });
        turn(event.text, id, at);
      },
      note: (type, data) => log(type, data),
      failed: (reason) => log('mai_error', { reason }),
    },
    settings.realtime.silenceMs,
  );
  return { audio: (frame) => stream.send(frame), close: () => stream.close() };
}
