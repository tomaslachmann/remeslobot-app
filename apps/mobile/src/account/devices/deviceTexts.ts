import { confirmationTexts, type ConfirmationMethod } from '@/biometrics/biometricTexts';
import type { SigningFailureTexts } from '@/signature/signedAction';

/**
 * Texty oddílu Zařízení v Účtu (#1632, UC-5). Tykání. Texty kolem podpisu jsou volby agenta ke kontrole
 * zakladatelem (PR „Texty ke schválení“); kód z nich nic neskládá z přirozeného jazyka, jen dosadí jména a časy.
 */
export const deviceTexts = {
  title: 'Zařízení',
  loading: 'Načítám zařízení',

  /** Název zařízení podle platformy z API; neznámá platforma (novější server) je jen „Telefon“. */
  platforms: { ios: 'iPhone', android: 'Android' } as Readonly<Record<string, string>>,
  unknownPlatform: 'Telefon',
  thisPhone: 'Tento telefon',
  signedOutDevice: 'Odhlášené',
  /** Poslední použití: `when` je „dnes 14:02“, „včera 9:15“ nebo „17. 12. 9:15“. */
  lastUsed: (when: string) => `Naposledy použito ${when}`,
  today: 'dnes',
  yesterday: 'včera',

  signOut: 'Odhlásit',
  /** Co řekne čtečka u tlačítka na řádku: kterého zařízení se týká. */
  signOutSpoken: (name: string, lastUsed: string) => `Odhlásit ${name}, ${lastUsed}`,
  notSignedIn: 'Nejsi přihlášený, nic se neodhlásilo.',
  signedOutNow: 'Zařízení odhlášené.',
  alreadySignedOut: 'Zařízení už bylo odhlášené.',

  sheetTitle: 'Odhlásit zařízení?',
  sheetLead: (name: string, lastUsed: string) => `${name}, ${lastUsed}. Přestane mít přístup k tvému účtu. Přihlásit se na něm půjde zase kdykoli.`,
  sheetExplain: (method: ConfirmationMethod) => `Odhlášení potvrdíš ${confirmationTexts[method].by}.`,
  sheetConfirm: 'Potvrdit a odhlásit',
  sheetCancel: 'Zrušit',
  /** Co systém ukáže u dotazu na obličej nebo kód. */
  reason: 'Potvrdit odhlášení zařízení',

  /** Neúspěchy podle stálých kódů podpisu v telefonu (`SigningFailure`) a odmítnutí serveru (#515). */
  failures: (method: ConfirmationMethod) => ({
    cancelled: 'Potvrzení se nedokončilo, nic se neodhlásilo.',
    unavailable: 'Telefon to teď neumí potvrdit. Nastav si v telefonu kód.',
    failed: 'Ověření v telefonu se nepovedlo, nic se neodhlásilo. Zkus to znovu.',
    missing: 'Potvrzování v telefonu není nastavené, nic se neodhlásilo. Zkontroluj, že máš nastavený kód telefonu, a zkus to znovu.',
    // TODO(#1785): podpis na Androidu.
    unsupported: 'Odhlásit jiné zařízení zatím umí jen iPhone, nic se neodhlásilo.',
    unregistered: 'Potvrzování se ještě nenastavilo, nic se neodhlásilo. Zkontroluj připojení a zkus to znovu.',
    signature_required: `Odhlášení musíš potvrdit ${confirmationTexts[method].by}. Zkus to znovu.`,
    signing_key_exists: 'Potvrzování v tomhle telefonu přestalo platit, nic se neodhlásilo. Odhlas se a přihlas znovu.',
    rejected_signature: 'Potvrzení z tohohle telefonu neprošlo, nic se neodhlásilo. Když se to opakuje, odhlas se a přihlas znovu.',
    current_device: 'Tenhle telefon se odhlásí tlačítkem „Odhlásit se“ dole na obrazovce.',
  }) satisfies SigningFailureTexts,
} as const;
