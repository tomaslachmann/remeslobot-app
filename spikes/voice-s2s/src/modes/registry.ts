// Registr režimů hovoru (přepínač `?mode=` v answer_url / socketu).
import { liveMode } from './live/client/client-mode.ts';
import { liveOaiMode } from './live/responses/responses-mode.ts';
import type { VoiceMode } from './mode.ts';
import { pipelineMode } from './pipeline/pipeline-mode.ts';
import { brainMode } from './realtime/brain/brain-mode.ts';
import { voiceMode } from './realtime/voice/voice-mode.ts';

const modes: readonly VoiceMode[] = [liveMode, liveOaiMode, brainMode, voiceMode, pipelineMode];

export function voiceModeNamed(name: string): VoiceMode {
  const mode = modes.find((candidate) => candidate.name === name);
  if (mode === undefined) throw new Error(`Neznámý režim ${name} (${modes.map((m) => m.name).join(', ')})`);
  return mode;
}
