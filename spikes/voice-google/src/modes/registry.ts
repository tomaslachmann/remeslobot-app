// Registr režimů spiku Google (`?mode=`). W10 (Gemini Live jen text → Azure Vlasta) tu není: native audio
// modely Live API umí jen výstup AUDIO (aistudio.google.com/docs/live-api/capabilities, 12. 11. 2026).
import type { VoiceMode } from '../../../voice-s2s/src/modes/mode.ts';
import { geminiLiveMode } from './live/gemini-live-mode.ts';

const modes: readonly VoiceMode[] = [geminiLiveMode];

export function voiceModeNamed(name: string): VoiceMode {
  const mode = modes.find((candidate) => candidate.name === name);
  if (mode === undefined) throw new Error(`Neznámý režim ${name} (${modes.map((m) => m.name).join(', ')})`);
  return mode;
}
