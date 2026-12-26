import { phoneResponse } from '../synthesis/phone/response.ts';
import type { Outbound } from './outbound.ts';

type PhoneResponse = Parameters<typeof phoneResponse>;

/**
 * Odpověď hovoru napojená na frontu. Skočení do řeči, oprava i konec hovoru přes signál fronty
 * ukončí i rozběhnutou placenou syntézu; fronta se zase dozví o konci a selhání odpovědi.
 */
export function callResponse(outbound: Outbound, id: string, synthesize: PhoneResponse[1], journal: PhoneResponse[3], voice?: PhoneResponse[4]) {
  const { write, finish, fail, signal } = outbound.writer(id);
  const response = phoneResponse(id, synthesize, write, journal, voice);
  signal.addEventListener('abort', response.cancel, { once: true });

  return {
    /** Věta schválená až po přerušení odpovědi není chyba, jen už nezazní. */
    write(text: string) {
      if (signal.aborted) return Promise.resolve();
      const spoken = response.write(text);
      void spoken.catch(fail);
      return spoken;
    },
    end() {
      const done = response.end();
      void done.then(finish, fail);
      return done;
    },
  };
}
