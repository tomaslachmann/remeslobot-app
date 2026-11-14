// `check=repair`: text jde do hlasu hned, soudce běží souběžně. Po zamítnutí se zvuk zastaví na konci právě
// hraného úseku syntézy (bez `clear`, ať se neuřízne slovo) a teprve potom se zruší syntéza zbytku.
import type { CheckMode } from '../check-mode.ts';

export const optimistic: CheckMode = {
  name: 'repair',
  speaksAhead: true,
  async stop({ responseId, outbound, ttsPending, cancelSpeech }) {
    try {
      const stop = await outbound.stopAtSegmentEnd(responseId, ttsPending);
      return { boundary: stop.boundary, audible: stop.audioStarted, droppedMs: stop.droppedMs };
    } finally {
      cancelSpeech();
    }
  },
};
