// Režim kontroly vět (`&check=`): kdy jde text do hlasu a jak se zastaví odpověď, kterou soudce zamítl.
// Varianty jsou moduly v registru (registry.ts); výstup se podle režimu nevětví, mluví jen s tímto rozhraním.
import type { OutboundAudio } from '../../../../../audio/outbound.ts';

/** Kde se zamítnutá odpověď zastavila a jestli z ní volající mohl něco slyšet. */
export type RejectionStop = {
  boundary: 'not_started' | 'segment_end' | 'already_sent' | 'interrupted';
  audible: boolean;
  droppedMs: number;
};

export type RejectedSpeech = {
  responseId: string;
  outbound: Pick<OutboundAudio, 'stopAtSegmentEnd'>;
  /** Syntéza této odpovědi ještě běží. */
  ttsPending: boolean;
  /** Zruší syntézu zbytku odpovědi; volat až po hranici zvuku, ať se neuřízne slovo. */
  cancelSpeech(): void;
};

export type CheckMode = {
  readonly name: string;
  /** Text jde do hlasu hned a soudce běží souběžně (true), nebo až po schválení věty (false). */
  readonly speaksAhead: boolean;
  /** Zastaví hlas odpovědi, ve které soudce zamítl větu. `clear` pro Vonage tu není, ten patří jen skočení do řeči. */
  stop(speech: RejectedSpeech): Promise<RejectionStop>;
};
