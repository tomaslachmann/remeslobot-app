import { defaultAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Texty obrazovky místnosti na jednom místě. „Zpět k Báře“ a „Všechno“ jsou
 * z návrhu (hlavička, 17a); prázdné stavy a popisky pro čtečku návrh nekreslí, jsou to volby
 * agenta k #183 (prázdná místnost podle rozhodnutí manažera k #183).
 * Jméno parťáka a jeho tvary („k Báře“, „Bářiny“) jsou data z API (#457, `useAssistant`).
 */
export const roomTexts = {
  /** TODO(#457, díl B2): čte už jen šuplík (`drawerTexts`); zmizí, až bude brát jméno z `useAssistant`. */
  assistantName: defaultAssistant.name,
  // TODO(#1645): předložka „k“ je napevno; po přejmenování větou („ke Kláře“) ji musí s tvarem dodat server.
  back: ({ forms }: Assistant) => `Zpět k ${forms.dative}`,
  everyone: (name: string, { forms }: Assistant) => `Místnost · ${name} vidí tvoje i ${forms.possessive_plural} zprávy`,
  nobody: (name: string) => `Místnost · ${name} tyhle zprávy nevidí`,
  narrowed: (job: string) => `Místnost · zúženo na ${job}`,
  /** Kontakt, který zákazník uvedl sám a nikdo ho neověřil (#804); hodnota je ze serveru. */
  unverifiedContact: (value: string) => `${value} (neověřené)`,
  /** Místo realizace (#867): text adresy je od zákazníka nebo řemeslníka ze serveru; neověřenou řemeslník pozná. */
  site: ({ address, verified }: { readonly address: string; readonly verified: boolean }) => (verified ? address : `${address} (neověřená adresa)`),
  all: 'Všechno',
  filter: 'Zúžit historii na zakázku',
  retry: 'Zkusit znovu',
  loading: 'Načítám historii místnosti',
  loadingOlder: 'Načítám starší zprávy',
  empty: { title: 'Zatím tu nic není', message: 'Jakmile si napíšete, uvidíš tu každou zprávu, kdo ji psal a kudy šla.' },
  emptyJob: { title: 'K téhle zakázce tu nic není', message: 'Zprávy k ní se tu ukážou, jakmile o ní bude řeč.' },
  /** Psaní zákazníkovi (17b); text pod polem, když kanál zvolený není, a popisky jsou volby agenta k #184. */
  composer: {
    placeholder: 'Napiš zprávu…',
    chooseChannel: 'Vyber kanál',
    channel: (label: string) => `Kanál: ${label}`,
    channelsTitle: 'Kudy to poslat',
    chooseHint: 'Vyber, kudy to má odejít.',
    /** Podpis pod polem je součást zprávy: čtečka ho tak i řekne. */
    signOffLabel: (signOff: string) => `Podpis zprávy: ${signOff}`,
    stillSending: 'Ještě to odesílám, chvilku počkej.',
    /** Mail a SMS odcházejí po minutě na vrácení, výloha hned (rozhodnutí manažera k #180). */
    channelHints: {
      sms: 'Odejde přesně takhle, pod tvým jménem, přes SMS. Minutu to půjde vrátit.',
      email: 'Odejde přesně takhle, pod tvým jménem, e-mailem. Minutu to půjde vrátit.',
      storefront: 'Odejde přesně takhle, pod tvým jménem, přes výlohu.',
    },
    /** Není kudy psát (rozhodnutí manažera k #180); jméno v 3. pádu dodává model, bez něj věta o člověku nemluví. */
    unreachable: (dative: string | null) => `${dative ?? 'Sem'} teď nemám jak napsat, nemám na to kontakt.`,
  },
  undo: 'Vrátit',
  /** Hlášení po „Vrátit“ (místnost i šuplík, #1055): čekající zpráva neodešla („nic neodešlo“ je z návrhu). */
  undone: 'Vráceno, nic neodešlo.',
  /**
   * Vrácený nový pokus zprávy, jejíž dřívější pokus možná došel (#1055): zpráva je zase „neznámá“,
   * takže věta netvrdí, že nic neodešlo; „Nevím, jestli došla“ je odznak téže zprávy.
   */
  undoneToUnknown: 'Vráceno, nový pokus neodejde. Nevím ale, jestli zpráva došla.',
} as const;
