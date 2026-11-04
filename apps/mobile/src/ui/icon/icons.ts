import type { Icon, IconWeight } from 'phosphor-react-native';
import { CaretLeftIcon } from 'phosphor-react-native/src/icons/CaretLeft';
import { CheckIcon } from 'phosphor-react-native/src/icons/Check';
import { CheckCircleIcon } from 'phosphor-react-native/src/icons/CheckCircle';
import { ClockIcon } from 'phosphor-react-native/src/icons/Clock';
import { CloudSlashIcon } from 'phosphor-react-native/src/icons/CloudSlash';
import { DownloadSimpleIcon } from 'phosphor-react-native/src/icons/DownloadSimple';
import { EnvelopeSimpleIcon } from 'phosphor-react-native/src/icons/EnvelopeSimple';
import { EyeIcon } from 'phosphor-react-native/src/icons/Eye';
import { MicrophoneIcon } from 'phosphor-react-native/src/icons/Microphone';
import { NavigationArrowIcon } from 'phosphor-react-native/src/icons/NavigationArrow';
import { PhoneIncomingIcon } from 'phosphor-react-native/src/icons/PhoneIncoming';
import { SparkleIcon } from 'phosphor-react-native/src/icons/Sparkle';
import { StopIcon } from 'phosphor-react-native/src/icons/Stop';
import { WarningIcon } from 'phosphor-react-native/src/icons/Warning';
import { WarningCircleIcon } from 'phosphor-react-native/src/icons/WarningCircle';
import { XIcon } from 'phosphor-react-native/src/icons/X';

/** Ikona z Phosphoru a řez, ve kterém ji kreslí návrh. */
export type IconEntry = { readonly glyph: Icon; readonly weight: IconWeight };

/**
 * Registr ikon aplikace (Phosphor jako v návrhu: bold pro linku, fill pro aktivní stav
 * a mikrofon). Ikony se berou po jedné ze zdrojů balíčku, ať se do aplikace nedostane celá
 * sada. Nová ikona = nový záznam tady.
 */
export const icons = {
  back: { glyph: CaretLeftIcon, weight: 'bold' },
  check: { glyph: CheckIcon, weight: 'bold' },
  checkCircle: { glyph: CheckCircleIcon, weight: 'fill' },
  clock: { glyph: ClockIcon, weight: 'bold' },
  close: { glyph: XIcon, weight: 'bold' },
  cloudSlash: { glyph: CloudSlashIcon, weight: 'bold' },
  download: { glyph: DownloadSimpleIcon, weight: 'bold' },
  email: { glyph: EnvelopeSimpleIcon, weight: 'bold' },
  eye: { glyph: EyeIcon, weight: 'bold' },
  microphone: { glyph: MicrophoneIcon, weight: 'fill' },
  navigate: { glyph: NavigationArrowIcon, weight: 'bold' },
  phoneIncoming: { glyph: PhoneIncomingIcon, weight: 'bold' },
  sparkle: { glyph: SparkleIcon, weight: 'fill' },
  stop: { glyph: StopIcon, weight: 'fill' },
  warning: { glyph: WarningCircleIcon, weight: 'bold' },
  warningTriangle: { glyph: WarningIcon, weight: 'bold' },
} as const satisfies Record<string, IconEntry>;

export type IconName = keyof typeof icons;
