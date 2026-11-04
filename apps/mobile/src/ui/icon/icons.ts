import type { Icon, IconWeight } from 'phosphor-react-native';
import { ArchiveIcon } from 'phosphor-react-native/src/icons/Archive';
import { ArrowUpIcon } from 'phosphor-react-native/src/icons/ArrowUp';
import { CaretLeftIcon } from 'phosphor-react-native/src/icons/CaretLeft';
import { CaretUpIcon } from 'phosphor-react-native/src/icons/CaretUp';
import { CheckIcon } from 'phosphor-react-native/src/icons/Check';
import { CheckCircleIcon } from 'phosphor-react-native/src/icons/CheckCircle';
import { ClockIcon } from 'phosphor-react-native/src/icons/Clock';
import { CloudSlashIcon } from 'phosphor-react-native/src/icons/CloudSlash';
import { DownloadSimpleIcon } from 'phosphor-react-native/src/icons/DownloadSimple';
import { EnvelopeSimpleIcon } from 'phosphor-react-native/src/icons/EnvelopeSimple';
import { EyeIcon } from 'phosphor-react-native/src/icons/Eye';
import { KeyboardIcon } from 'phosphor-react-native/src/icons/Keyboard';
import { LockSimpleIcon } from 'phosphor-react-native/src/icons/LockSimple';
import { MicrophoneIcon } from 'phosphor-react-native/src/icons/Microphone';
import { NavigationArrowIcon } from 'phosphor-react-native/src/icons/NavigationArrow';
import { PhoneIcon } from 'phosphor-react-native/src/icons/Phone';
import { PhoneIncomingIcon } from 'phosphor-react-native/src/icons/PhoneIncoming';
import { SparkleIcon } from 'phosphor-react-native/src/icons/Sparkle';
import { StopIcon } from 'phosphor-react-native/src/icons/Stop';
import { UsersThreeIcon } from 'phosphor-react-native/src/icons/UsersThree';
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
  archive: { glyph: ArchiveIcon, weight: 'bold' },
  arrowUp: { glyph: ArrowUpIcon, weight: 'bold' },
  back: { glyph: CaretLeftIcon, weight: 'bold' },
  caretUp: { glyph: CaretUpIcon, weight: 'bold' },
  check: { glyph: CheckIcon, weight: 'bold' },
  checkCircle: { glyph: CheckCircleIcon, weight: 'fill' },
  clock: { glyph: ClockIcon, weight: 'bold' },
  close: { glyph: XIcon, weight: 'bold' },
  cloudSlash: { glyph: CloudSlashIcon, weight: 'bold' },
  download: { glyph: DownloadSimpleIcon, weight: 'bold' },
  email: { glyph: EnvelopeSimpleIcon, weight: 'bold' },
  eye: { glyph: EyeIcon, weight: 'bold' },
  keyboard: { glyph: KeyboardIcon, weight: 'regular' },
  lock: { glyph: LockSimpleIcon, weight: 'bold' },
  microphone: { glyph: MicrophoneIcon, weight: 'fill' },
  navigate: { glyph: NavigationArrowIcon, weight: 'bold' },
  phone: { glyph: PhoneIcon, weight: 'bold' },
  phoneIncoming: { glyph: PhoneIncomingIcon, weight: 'bold' },
  sparkle: { glyph: SparkleIcon, weight: 'fill' },
  stop: { glyph: StopIcon, weight: 'fill' },
  usersThree: { glyph: UsersThreeIcon, weight: 'bold' },
  warning: { glyph: WarningCircleIcon, weight: 'bold' },
  warningTriangle: { glyph: WarningIcon, weight: 'bold' },
} as const satisfies Record<string, IconEntry>;

export type IconName = keyof typeof icons;
