import type { Meta, StoryObj } from '@storybook/react-native';
import { networkFailure } from '@/api/rejection';
import { Button } from '@/ui/controls/button/Button';
import { accountTexts } from './accountTexts';
import { deletionTexts } from './deletion/deletionTexts';
import { CompanyView } from './company/CompanySection';
import { registered } from './company/companyFixtures';
import { AccessGrantsView } from './accessGrants/AccessGrantsSection';
import { allGiven, nothingGiven } from './accessGrants/accessFixtures';
import type { AccessGrant } from './accessGrants/kinds/accessKind';
import { SettingsView } from './settings/SettingsSection';
import { hajek, told } from './settings/settingsFixtures';
import { DevicesView } from './devices/DevicesSection';
import { lostPhone, now, secondPhone, signedOutPhone, thisPhone } from './devices/deviceFixtures';
import type { OwnDevice } from './devices/useDevices';
import { UnlockView } from './unlock/UnlockSection';
import type { BiometricSetting } from '@/biometrics/BiometricLock';
import { AccountView } from './AccountScreen';
import { NoCompanyScreen } from './noCompany/NoCompanyScreen';
import type { AccountOverview, AccountRead } from './overview/useAccountOverview';

/**
 * Obrazovka Účet (#315, návrh 22a) a obrazovka pro uživatele bez firmy nad daty v paměti, bez serveru
 * a navigace. Dokumenty a odhlášení jsou tu jen tlačítka, ať ukázka nikoho neodhlásí; list s potvrzením
 * odhlášení je spodní list (`ui/sheet/BottomSheet.stories.tsx`).
 */
const noop = () => undefined;

const pilot: AccountOverview = {
  plan: 'assistant',
  minutes: { used: 0, included: 60, month_start: '2026-12-01T09:00:00+01:00' },
  overage_cap: 20_000,
  model_spend: { spent: 4_250, soft_cap: 10_000, hard_cap: 30_000, state: 'below' },
  mode: 'trial',
  mode_reason: null,
  payment: null,
};

const loaded = (overview: AccountOverview): AccountRead => ({ overview, loading: false, failure: null, retry: noop });

const devicesRead = (devices: OwnDevice[]) => ({ devices, loading: false, failure: null, retry: noop });

type AccountProps = {
  read: AccountRead;
  devices?: OwnDevice[];
  /** Přístupy z oddílu Přístupy. */
  access?: AccessGrant[];
  denied?: string | null;
  available?: boolean;
  /** Neúspěch změny přístupu. */
  accessError?: string | null;
  /** Neúspěch odhlášení cizího zařízení. */
  signOutError?: string | null;
  unlock?: BiometricSetting;
};

function Account({ read, devices = [thisPhone, lostPhone], access = allGiven, denied = null, available = true, accessError = null, signOutError = null, unlock = 'on' }: AccountProps) {
  return (
    <AccountView
      read={read}
      lead="František Hájek · Hájek podlahy"
      onBack={noop}
      company={<CompanyView read={{ details: registered, loading: false, failure: null, retry: noop }} onChange={noop} />}
      settings={<SettingsView read={{ settings: told, nameForms: hajek, loading: false, failure: null, retry: noop }} onChange={noop} />}
      access={<AccessGrantsView read={{ grants: access, loading: false, failure: null, retry: noop }} busy={false} error={accessError} pending={null} denied={denied} available={() => available} onToggle={noop} onConfirm={noop} onClose={noop} />}
      devices={<DevicesView read={devicesRead(devices)} now={now} method="faceId" busy={false} error={signOutError} pending={null} onSignOut={noop} onConfirm={noop} onClose={noop} />}
      unlock={<UnlockView kind="faceId" setting={unlock} busy={false} failure={null} onToggle={noop} />}
      documents={<Button label="Ochrana osobních údajů" variant="secondary" onPress={noop} />}
      signOut={
        <>
          <Button label={accountTexts.signOut} variant="link" onPress={noop} />
          <Button label={deletionTexts.action} variant="irreversibleLink" onPress={noop} />
        </>
      }
    />
  );
}

const meta = { title: 'Účet/Obrazovka Účet', component: Account, args: { read: loaded(pilot) } } satisfies Meta<typeof Account>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Pilotní firma: platby vypnuté, útrata pod stropy, minuty se zatím nepočítají (#321). */
export const Pilot: Story = { name: 'Pilot bez platby' };

/** Přes měkký strop útraty Bára šetří. */
export const Saving: Story = { name: 'Šetří', args: { read: loaded({ ...pilot, minutes: { ...pilot.minutes, used: 38 }, model_spend: { ...pilot.model_spend, spent: 15_000, state: 'soft' } }) } };

/** Úsporný režim z tvrdého stropu se stavem a důvodem. */
export const Reduced: Story = {
  name: 'Úsporný režim (tvrdý strop)',
  args: { read: loaded({ ...pilot, mode: 'reduced', mode_reason: 'hard_cap', model_spend: { ...pilot.model_spend, spent: 30_100, state: 'hard' } }) },
};

/** Zapnuté platby: řádek platby s DPH a koncem zkušebního období. */
export const Payments: Story = {
  name: 'Se zapnutými platbami',
  args: {
    read: loaded({
      ...pilot,
      minutes: { ...pilot.minutes, used: 64, included: 100 },
      payment: { price_point: 49_900, price_point_with_vat: 60_379, currency: 'CZK', billing_period: 'month', trial_ends_at: '2026-12-31T23:59:59+01:00' },
    }),
  },
};


/** Zařízení: tento telefon, starý telefon s „Odhlásit“, druhý iPhone a už odhlášené zařízení. */
export const Devices: Story = { name: 'Víc zařízení', args: { devices: [thisPhone, secondPhone, lostPhone, signedOutPhone] } };

/** Jediné zařízení: bez tlačítka. */
export const OnlyDevice: Story = { name: 'Jediné zařízení', args: { devices: [thisPhone] } };

/** Podpis se nedokončil: nic se neodhlásilo, řádek zůstává. */
export const SignOutFailed: Story = { name: 'Odhlášení bez podpisu', args: { signOutError: 'Podpis se nedokončil, nic se neodhlásilo.' } };

/** Přístupy: nic nedané (kalendář odmítnutý, kontakty odebrané). */
export const AccessNothingGiven: Story = { name: 'Přístupy nic nedané', args: { access: nothingGiven } };

export const PermissionDenied: Story = { name: 'Telefon zamítl kalendář', args: { access: nothingGiven, denied: 'calendar' } };
export const WithoutNativeModules: Story = { name: 'Přístupy bez nativních modulů', args: { access: nothingGiven, available: false } };

/** Vypnutí přístupu se nepovedlo: důvod nad řádky, vypínače zůstávají. */
export const AccessFailed: Story = { name: 'Přístup se nepodařilo změnit', args: { accessError: networkFailure.message } };

/** Odemykání vypnuté: přepínač a nic dalšího. */
export const UnlockOff: Story = { name: 'Odemykání vypnuté', args: { unlock: 'off' } };

export const Loading: Story = { name: 'Načítá se', args: { read: { overview: null, loading: true, failure: null, retry: noop } } };

export const Failed: Story = { name: 'Chyba načtení', args: { read: { overview: null, loading: false, failure: networkFailure.message, retry: noop } } };

/** Uživatel bez firmy: text a odhlášení, nic jiného. */
export const NoCompany: Story = { name: 'Bez firmy', render: () => <NoCompanyScreen signOut={<Button label={accountTexts.signOut} onPress={noop} />} /> };
