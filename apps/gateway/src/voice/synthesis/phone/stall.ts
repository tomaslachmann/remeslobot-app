import { SpeechFailed, type SpeechRequest, type SpeechSynthesizer } from '../speech.ts';

/**
 * Syntéza, která nesmí ztichnout: když první nebo další kousek zvuku nepřijde do limitu, požadavek
 * u poskytovatele se zruší a volající dostane selhání hlasu, ne zrušení (záloha #254).
 */
export async function* withStallLimit(synthesize: SpeechSynthesizer, request: SpeechRequest, limitMs: number) {
  const stalled = new AbortController();
  const timer = setTimeout(() => stalled.abort(new SpeechFailed('speech_failed')), limitMs);
  try {
    for await (const chunk of synthesize({ ...request, signal: AbortSignal.any([request.signal, stalled.signal]) })) {
      timer.refresh();
      yield chunk;
    }
    stalled.signal.throwIfAborted();
  } catch (error) {
    // Přerušené čtení může skončit i obecnou chybou proudu.
    throw stalled.signal.aborted ? stalled.signal.reason : error;
  } finally {
    clearTimeout(timer);
  }
}
