// `check=sentence`: do hlasu jdou jen schválené věty. Zamítnutá věta ani věty po ní do syntézy nedošly,
// takže není co zastavovat; schválené věty před ní dozní.
import type { CheckMode } from '../check-mode.ts';

export const blocking: CheckMode = {
  name: 'sentence',
  speaksAhead: false,
  stop: async () => ({ boundary: 'not_started', audible: false, droppedMs: 0 }),
};
