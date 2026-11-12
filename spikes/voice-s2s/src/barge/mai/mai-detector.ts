// `barge=mai`: zvuk volajícího jde paralelně do MAI. První neprázdný interim, zatímco Bára mluví, ji zastaví
// (jednou za promluvu; další promluva = nový final nebo ticho). Práh je zatím „jakýkoli text“, falešná
// spuštění („mhm“, šum) měří scénář `barge`. MAI dělí řeč i na „ehm“, proto jen zastavuje, konec tahu ne.
import { openMai } from '../../stt/mai.ts';
import type { BargeDeps, BargeDetector } from '../barge.ts';

export function maiDetector({ playing, interrupt, log }: BargeDeps): BargeDetector {
  let firedForUtterance = false;
  let interims = 0;
  const stream = openMai(
    {
      transcript(event) {
        if (event.kind === 'final') {
          log('mai_final', { text: event.text, start: event.start, end: event.end, interims });
          firedForUtterance = false;
          return;
        }
        interims++;
        if (firedForUtterance || !playing()) return;
        firedForUtterance = true;
        const at = Date.now();
        log('mai_barge', { at, text: event.text, audio_start: event.start });
        interrupt(at, event.text);
      },
      note: (type, data) => log(type, data),
      failed: (reason) => log('mai_error', { reason }),
    },
    500,
  );
  return { audio: (frame) => stream.send(frame), close: () => stream.close() };
}
