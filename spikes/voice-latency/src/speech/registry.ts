// Registr syntéz. Nová syntéza (např. Azure Speech pro variantu B) = nový modul a řádek tady.
import { dryRun } from './none/dry-run.ts';
import { socketSay } from './socket/socket-audio.ts';
import type { SpeechOutput } from './speech.ts';
import { vonageTalk } from './talk/vonage-talk.ts';

const outputs: Record<string, SpeechOutput> = { talk: vonageTalk, socket: socketSay, none: dryRun };

export function speechOutput(name: string): SpeechOutput {
  const output = outputs[name];
  if (output === undefined) throw new Error(`Neznámá syntéza: ${name} (${Object.keys(outputs).join(', ')})`);
  return output;
}
