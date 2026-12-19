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
  sheetExplain: 'Odhlášení potvrdíš podpisem. Telefon se zeptá na obličej nebo kód.',
  sheetConfirm: 'Podepsat a odhlásit',
  sheetCancel: 'Zrušit',
  /** Co systém ukáže u dotazu na obličej nebo kód. */
  reason: 'Podepsat odhlášení zařízení',

  /** Neúspěchy podle stálých kódů podpisu v telefonu (`SigningFailure`) a odmítnutí serveru (#515). */
  failures: {
    cancelled: 'Podpis se nedokončil, nic se neodhlásilo.',
    unavailable: 'Telefon teď podepsat neumí. Podpis potřebuje nastavený kód telefonu.',
    failed: 'Podpis v telefonu se nepovedl, nic se neodhlásilo. Zkus to znovu.',
    missing: 'V telefonu chybí klíč pro podpis, nic se neodhlásilo. Zkontroluj, že máš nastavený kód telefonu, a zkus to znovu.',
    // TODO(#1785): podpis na Androidu.
    unsupported: 'Odhlásit jiné zařízení zatím umí jen iPhone, nic se neodhlásilo.',
    unregistered: 'Klíč pro podpis se zatím nedostal na server, nic se neodhlásilo. Zkontroluj připojení a zkus to znovu.',
    signature_required: 'Odhlášení se musí podepsat. Zkus to znovu.',
    signing_key_exists: 'Server má pro tenhle telefon jiný klíč pro podpis, nic se neodhlásilo. Odhlas se a přihlas znovu.',
    rejected_signature: 'Podpis z tohohle telefonu neprošel, nic se neodhlásilo. Když se to opakuje, odhlas se a přihlas znovu.',
    current_device: 'Tenhle telefon se odhlásí tlačítkem „Odhlásit se“ dole na obrazovce.',
  } satisfies SigningFailureTexts,
} as const;
