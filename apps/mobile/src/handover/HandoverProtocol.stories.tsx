import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { sampleSignature } from '@/ui/controls/signaturePad/signatureFixtures';
import { emptySignature } from '@/ui/controls/signaturePad/strokes';
import { HandoverProtocolView } from './HandoverProtocolScreen';
import { handoverTexts } from './handoverTexts';
import type { HandoverProtocol } from './signature/signHandoverProtocol';
import type { HandoverProtocolState } from './useHandoverProtocol';

/**
 * Předávací protokol s podpisem prstem (#280) nad daty v paměti, bez serveru a navigace: načítání, prázdná plocha,
 * podepsaná plocha, ukládání, neúspěch, bez připojení a podepsaný protokol. Kreslit jde v příběhu „Plocha podpisu · Zkusit“.
 */
const noop = () => undefined;

const draft: HandoverProtocol = {
  id: 'protocol-1',
  job_id: 'job-1',
  version: 3,
  work: 'Položená vinylová podlaha v obýváku a v chodbě včetně lišt. Starý koberec odvezený.',
  reservations: 'Chybí lišta v předsíni, doplníme do pátku.',
  photo_file_ids: ['file-1', 'file-2'],
  signature_file_id: null,
  signed_at: null,
};

const signed: HandoverProtocol = { ...draft, version: 4, signature_file_id: 'file-9', signed_at: '2026-12-22T10:30:00.000000Z' };

const idle: HandoverProtocolState = {
  read: { data: draft, loading: false, failure: null, retry: noop },
  signature: emptySignature,
  draw: noop,
  clear: noop,
  save: noop,
  note: '',
  writeNote: noop,
  noteLimit: 5000,
  changed: false,
  saving: false,
  online: true,
  failure: null,
  justSigned: false,
};

const meta = {
  title: 'Obrazovky/Předávací protokol',
  component: HandoverProtocolView,
  parameters: { layout: 'fullscreen' },
  args: { year: 2026, back: { ...handoverTexts.backToJob, onPress: noop }, state: idle },
} satisfies Meta<typeof HandoverProtocolView>;

export default meta;

type Story = StoryObj<typeof meta>;

const storyOf = (name: string, state: Partial<HandoverProtocolState>): Story => ({ name, args: { state: { ...idle, ...state } } });

export const Empty: Story = { name: 'Čeká na podpis' };
export const NoReservations = storyOf('Bez výhrad a fotek', { read: { ...idle.read, data: { ...draft, reservations: null, photo_file_ids: [] } } });
export const Inked = storyOf('Zákazník se podepsal', { signature: sampleSignature });
export const WithNote = storyOf('Zákazník připsal výhradu', { note: 'Škrábanec na dveřích sprchy.', signature: sampleSignature });
export const Changed = storyOf('Text se po podpisu změnil', { changed: true });
export const Saving = storyOf('Ukládá se', { signature: sampleSignature, saving: true });
export const Failed = storyOf('Uložení selhalo', { signature: sampleSignature, failure: networkFailure.message });
export const Offline = storyOf('Bez připojení', { signature: sampleSignature, online: false });
export const JustSigned = storyOf('Právě podepsáno', { read: { ...idle.read, data: signed }, justSigned: true });
export const Signed = storyOf('Podepsaný dřív', { read: { ...idle.read, data: signed } });
export const Loading = storyOf('Načítá se', { read: { data: null, loading: true, failure: null, retry: noop } });
export const Unreadable = storyOf('Protokol se nenačetl', { read: { data: null, loading: false, failure: networkFailure.message, retry: noop } });
