import { View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import type { AskBarInput } from './askBarProps';
import { voiceStates, type VoiceStateName } from './voice/voiceStates';

type Props = AskBarInput & {
  /** Stav hlasu; dodá ho nahrávání (#282). Výchozí je klid. */
  voice?: VoiceStateName;
};

/**
 * Lišta „Zeptej se Báry“ (návrh „Vstup a hlavička“, „Hlas · nahrávání“, 12): jedna všude,
 * vždy dole. Vzhled a ohlášení bere ze stavu hlasu v registru `voiceStates`, začátek pole
 * a nápovědu z druhu v `askBarKinds`.
 */
export function AskBar({ voice = 'idle', ...input }: Props) {
  const { Bar, Backdrop, announcement } = voiceStates[voice];
  useAnnouncement(announcement);

  return (
    <View>
      <Backdrop />
      <Bar {...input} />
    </View>
  );
}
