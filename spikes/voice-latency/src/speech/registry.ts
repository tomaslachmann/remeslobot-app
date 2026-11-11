// Registr syntéz: `talk` = Vonage talk (A), `azure` / `openai` = cloudové TTS do WebSocketu (B),
// `socket` = macOS say do WebSocketu (B bez cloudu), `none` = suchý běh. Nová syntéza = modul a řádek tady.
import { dryRun } from './none/dry-run.ts';
import { azureSynth } from './socket/azure-synth.ts';
import { openaiSynth } from './socket/openai-synth.ts';
import { saySynth } from './socket/say-synth.ts';
import { socketAudio } from './socket/socket-audio.ts';
import type { SpeechOutput } from './speech.ts';
import { vonageTalk } from './talk/vonage-talk.ts';

const outputs: Record<string, SpeechOutput> = {
  talk: vonageTalk,
  azure: socketAudio('azure', azureSynth),
  openai: socketAudio('openai', openaiSynth),
  socket: socketAudio('socket', saySynth),
  none: dryRun,
};

export function speechOutput(name: string): SpeechOutput {
  const output = outputs[name];
  if (output === undefined) throw new Error(`Neznámá syntéza: ${name} (${Object.keys(outputs).join(', ')})`);
  return output;
}
