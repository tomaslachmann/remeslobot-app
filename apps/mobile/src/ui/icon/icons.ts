import type { Icon, IconWeight } from 'phosphor-react-native';
import { AirplaneTiltIcon } from 'phosphor-react-native/src/icons/AirplaneTilt';
import { ArchiveIcon } from 'phosphor-react-native/src/icons/Archive';
import { ArrowSquareOutIcon } from 'phosphor-react-native/src/icons/ArrowSquareOut';
import { ArrowUpIcon } from 'phosphor-react-native/src/icons/ArrowUp';
import { BankIcon } from 'phosphor-react-native/src/icons/Bank';
import { BellIcon } from 'phosphor-react-native/src/icons/Bell';
import { BrowserIcon } from 'phosphor-react-native/src/icons/Browser';
import { CalendarBlankIcon } from 'phosphor-react-native/src/icons/CalendarBlank';
import { CalendarCheckIcon } from 'phosphor-react-native/src/icons/CalendarCheck';
import { CameraIcon } from 'phosphor-react-native/src/icons/Camera';
import { CaretDownIcon } from 'phosphor-react-native/src/icons/CaretDown';
import { CaretLeftIcon } from 'phosphor-react-native/src/icons/CaretLeft';
import { CaretRightIcon } from 'phosphor-react-native/src/icons/CaretRight';
import { CaretUpIcon } from 'phosphor-react-native/src/icons/CaretUp';
import { ChatTextIcon } from 'phosphor-react-native/src/icons/ChatText';
import { CheckIcon } from 'phosphor-react-native/src/icons/Check';
import { CheckCircleIcon } from 'phosphor-react-native/src/icons/CheckCircle';
import { ChecksIcon } from 'phosphor-react-native/src/icons/Checks';
import { CircleIcon } from 'phosphor-react-native/src/icons/Circle';
import { ClockIcon } from 'phosphor-react-native/src/icons/Clock';
import { CloudSlashIcon } from 'phosphor-react-native/src/icons/CloudSlash';
import { CoinsIcon } from 'phosphor-react-native/src/icons/Coins';
import { DownloadSimpleIcon } from 'phosphor-react-native/src/icons/DownloadSimple';
import { EnvelopeSimpleIcon } from 'phosphor-react-native/src/icons/EnvelopeSimple';
import { EyeIcon } from 'phosphor-react-native/src/icons/Eye';
import { FingerprintIcon } from 'phosphor-react-native/src/icons/Fingerprint';
import { GearIcon } from 'phosphor-react-native/src/icons/Gear';
import { HammerIcon } from 'phosphor-react-native/src/icons/Hammer';
import { HandshakeIcon } from 'phosphor-react-native/src/icons/Handshake';
import { KeyboardIcon } from 'phosphor-react-native/src/icons/Keyboard';
import { LockSimpleIcon } from 'phosphor-react-native/src/icons/LockSimple';
import { MicrophoneIcon } from 'phosphor-react-native/src/icons/Microphone';
import { NavigationArrowIcon } from 'phosphor-react-native/src/icons/NavigationArrow';
import { NotebookIcon } from 'phosphor-react-native/src/icons/Notebook';
import { NotepadIcon } from 'phosphor-react-native/src/icons/Notepad';
import { PhoneIcon } from 'phosphor-react-native/src/icons/Phone';
import { PhoneIncomingIcon } from 'phosphor-react-native/src/icons/PhoneIncoming';
import { ReceiptIcon } from 'phosphor-react-native/src/icons/Receipt';
import { ScanSmileyIcon } from 'phosphor-react-native/src/icons/ScanSmiley';
import { ShareNetworkIcon } from 'phosphor-react-native/src/icons/ShareNetwork';
import { SparkleIcon } from 'phosphor-react-native/src/icons/Sparkle';
import { StopIcon } from 'phosphor-react-native/src/icons/Stop';
import { StorefrontIcon } from 'phosphor-react-native/src/icons/Storefront';
import { TagIcon } from 'phosphor-react-native/src/icons/Tag';
import { TrashIcon } from 'phosphor-react-native/src/icons/Trash';
import { UsersIcon } from 'phosphor-react-native/src/icons/Users';
import { UsersThreeIcon } from 'phosphor-react-native/src/icons/UsersThree';
import { WarningIcon } from 'phosphor-react-native/src/icons/Warning';
import { WarningCircleIcon } from 'phosphor-react-native/src/icons/WarningCircle';
import { WaveformIcon } from 'phosphor-react-native/src/icons/Waveform';
import { XIcon } from 'phosphor-react-native/src/icons/X';

/** Ikona z Phosphoru a řez, ve kterém ji kreslí návrh. */
export type IconEntry = { readonly glyph: Icon; readonly weight: IconWeight };

/**
 * Registr ikon aplikace (Phosphor jako v návrhu: bold pro linku, fill pro aktivní stav
 * a mikrofon, regular pro linkové ikony Šuplíku s příponou `Line`). Ikony se berou po jedné
 * ze zdrojů balíčku, ať se do aplikace nedostane celá sada. Nová ikona = nový záznam tady.
 */
export const icons = {
  airplane: { glyph: AirplaneTiltIcon, weight: 'bold' },
  archive: { glyph: ArchiveIcon, weight: 'bold' },
  arrowUp: { glyph: ArrowUpIcon, weight: 'bold' },
  back: { glyph: CaretLeftIcon, weight: 'bold' },
  bank: { glyph: BankIcon, weight: 'bold' },
  bell: { glyph: BellIcon, weight: 'bold' },
  browser: { glyph: BrowserIcon, weight: 'bold' },
  calendar: { glyph: CalendarBlankIcon, weight: 'bold' },
  camera: { glyph: CameraIcon, weight: 'bold' },
  caretDown: { glyph: CaretDownIcon, weight: 'bold' },
  caretUp: { glyph: CaretUpIcon, weight: 'bold' },
  chatText: { glyph: ChatTextIcon, weight: 'bold' },
  check: { glyph: CheckIcon, weight: 'bold' },
  checkCircle: { glyph: CheckCircleIcon, weight: 'fill' },
  checks: { glyph: ChecksIcon, weight: 'bold' },
  chevron: { glyph: CaretRightIcon, weight: 'bold' },
  clock: { glyph: ClockIcon, weight: 'bold' },
  close: { glyph: XIcon, weight: 'bold' },
  cloudSlash: { glyph: CloudSlashIcon, weight: 'bold' },
  coins: { glyph: CoinsIcon, weight: 'bold' },
  download: { glyph: DownloadSimpleIcon, weight: 'bold' },
  email: { glyph: EnvelopeSimpleIcon, weight: 'bold' },
  eye: { glyph: EyeIcon, weight: 'bold' },
  gear: { glyph: GearIcon, weight: 'bold' },
  hammer: { glyph: HammerIcon, weight: 'bold' },
  lock: { glyph: LockSimpleIcon, weight: 'bold' },
  microphone: { glyph: MicrophoneIcon, weight: 'fill' },
  navigate: { glyph: NavigationArrowIcon, weight: 'bold' },
  openOutside: { glyph: ArrowSquareOutIcon, weight: 'bold' },
  phone: { glyph: PhoneIcon, weight: 'bold' },
  phoneIncoming: { glyph: PhoneIncomingIcon, weight: 'bold' },
  receipt: { glyph: ReceiptIcon, weight: 'bold' },
  shareNetwork: { glyph: ShareNetworkIcon, weight: 'bold' },
  sparkle: { glyph: SparkleIcon, weight: 'fill' },
  stop: { glyph: StopIcon, weight: 'fill' },
  storefront: { glyph: StorefrontIcon, weight: 'bold' },
  trash: { glyph: TrashIcon, weight: 'bold' },
  users: { glyph: UsersIcon, weight: 'bold' },
  usersThree: { glyph: UsersThreeIcon, weight: 'bold' },
  warning: { glyph: WarningCircleIcon, weight: 'bold' },
  warningTriangle: { glyph: WarningIcon, weight: 'bold' },
  waveform: { glyph: WaveformIcon, weight: 'bold' },
  // Linkové ikony (regular): dlaždice Šuplíku, „Odnes si všechno“, nehotový krok kapitoly (#427) a klávesnice v liště (#426).
  calendarCheckLine: { glyph: CalendarCheckIcon, weight: 'regular' },
  circleLine: { glyph: CircleIcon, weight: 'regular' },
  coinsLine: { glyph: CoinsIcon, weight: 'regular' },
  downloadLine: { glyph: DownloadSimpleIcon, weight: 'regular' },
  hammerLine: { glyph: HammerIcon, weight: 'regular' },
  fingerprintLine: { glyph: FingerprintIcon, weight: 'regular' },
  handshakeLine: { glyph: HandshakeIcon, weight: 'regular' },
  keyboardLine: { glyph: KeyboardIcon, weight: 'regular' },
  notebookLine: { glyph: NotebookIcon, weight: 'regular' },
  notepadLine: { glyph: NotepadIcon, weight: 'regular' },
  receiptLine: { glyph: ReceiptIcon, weight: 'regular' },
  scanSmileyLine: { glyph: ScanSmileyIcon, weight: 'regular' },
  tagLine: { glyph: TagIcon, weight: 'regular' },
  usersLine: { glyph: UsersIcon, weight: 'regular' },
} as const satisfies Record<string, IconEntry>;

export type IconName = keyof typeof icons;
