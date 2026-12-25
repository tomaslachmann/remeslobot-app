import { useEffect, useState } from 'react';
import { AppState } from 'react-native';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { defaultAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { prepareSpeech, speechPlayer, type Playback, type SpokenEntry } from './speechPlayer';
import { VoicePanel } from './VoicePanel';

const base = process.env.EXPO_PUBLIC_VOICE_URL?.replace(/\/$/, '');
// Token aplikace smí po HTTP jen na vývojový počítač v simulátoru.
const configured = !!base && (base.startsWith('https://') || (__DEV__ && /^http:\/\/(localhost|127\.0\.0\.1|10\.0\.2\.2)(:\d+)?$/.test(base)));

export function useSpeech(company: string, focused: boolean) {
  const { session } = useServices();
  const assistant = useAssistant();
  const [state, setState] = useState<Playback>('idle');
  const [muted, setMuted] = useState(false);
  const [player] = useState(() => speechPlayer(prepareSpeech, setState));
  const enabled = configured && assistant.name === defaultAssistant.name && focused;
  useEffect(() => {
    if (!enabled) return;
    const subscription = AppState.addEventListener('change', (next) => {
      if (next !== 'active') player.stop();
    });
    return () => {
      subscription.remove();
      player.stop();
    };
  }, [enabled, player]);

  const read = ({ id, seq }: SpokenEntry) => {
    const token = session.token();
    if (!enabled || !token || muted) return;
    void player.play({ uri: base + '/companies/' + company + '/speech/' + seq + '/' + id + '.wav', headers: { Authorization: 'Bearer ' + token } });
  };
  return {
    read: enabled && !muted ? read : undefined,
    stop: player.stop,
    panel: !enabled ? null : muted
      ? <Button variant="link" label="Zapnout hlas" onPress={() => setMuted(false)} />
      : <VoicePanel state={state} stop={player.stop} mute={() => { player.stop(); setMuted(true); }} />,
  };
}
