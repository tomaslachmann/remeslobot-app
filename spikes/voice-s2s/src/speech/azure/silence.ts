// Ticho na okrajích vět Azure (`&silence=`): výchozí `on` = zkrácené ticho ze spikes/voice-prompt
// (začátek 0 ms, konec 250 ms místo ~100–170 ms a ~750 ms), `off` = výchozí ticho Vlasty. Jen SSML (azure=sentence);
// stream přes Speech SDK SSML nemá, ticho tam zůstává výchozí.
import { TRIMMED_SILENCE } from '../../../../voice-prompt/src/azure/synthesize.ts';

const silences: Record<string, string> = { on: TRIMMED_SILENCE, off: '' };

export function speechSilence(name: string | null): string {
  const silence = silences[name ?? 'on'];
  if (silence === undefined) throw new Error(`Neznámé ticho ${name} (${Object.keys(silences).join(', ')})`);
  return silence;
}
