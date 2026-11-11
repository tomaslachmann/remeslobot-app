// Suchý běh pro lokální test bez hovoru: nic se nepřehrává, jen se zapíše čas.
import type { SpeechOutput } from '../speech.ts';

export const dryRun: SpeechOutput = {
  name: 'none',
  async speak(text) {
    const at = Date.now();
    return { text, sent_at: at, responded_at: at, speaking_until: at };
  },
};
