import { confirmationTexts, type ConfirmationMethod } from '@/biometrics/biometricTexts';
import type { SigningFailureTexts } from '@/signature/signedAction';
import { gendered } from '@/text/byGender';
import { assistantSays, inAssistantGender, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { ProposalType } from './proposalModule';

const forCustomer = 'Pro zákazníka';

/** „Další jsem neposlala“ v rodě parťáka (#457). */
const notSent = gendered('neposlala', 'neposlal');

/**
 * Texty návrhů v rozhovoru na jednom místě. „Ke schválení“, „Schválit“, „Ještě ne.“ a „Dobře.“ jsou
 * z návrhu (16b, 9a), „Jiný čas“ a „Odmítnout“ z 28a, „Potvrdit“ z ticketu. Věty otázek jsou volby
 * agenta k #171: návrh a kontrakt je nemají, server posílá jen odkazy. „Uvolnit“, „Ještě počkat“,
 * „Zapamatovat“ a „Zahodit“ jsou z `CONTEXT.md`, věta o víkendu ze serveru (`WeekendRemindersContent`).
 * „Poslat i tak“ a „Neposílat“ u stropu zpráv rozhodl zakladatel 7. 11. 2026, otázka za větou je
 * volba agenta k #665 podle `approval.resendAnyway`. „Otevřít místnost“ je z #547 a z plánu fází (fáze 3);
 * návrh tu volbu nekreslí.
 * Co věty a volby říkají o tom, kdo čte, je v rodě jeho účtu (bez rodu dosavadní tvar), rozhodnutí
 * zakladatele 11. 11. 2026 (#992).
 */
export const proposalTexts = {
  /** Co řekne čtečka, když návrh přijde, až když je rozhovor otevřený. */
  arrived: {
    notice: 'Mám pro tebe zprávu.',
    question: 'Mám na tebe otázku.',
    approval: 'Potřebuju od tebe schválení.',
  } satisfies { readonly [Type in ProposalType]: string },
  alreadyDecided: 'Už vyřízeno.',
  /** Karta s podpisem, o jejíž podpis server požádal (#1811) a která čeká: list se sám neotevřel nebo ho řemeslník zavřel. */
  signatureWaiting: 'Čeká na tvoje potvrzení.',
  openRoom: 'Otevřít místnost',
  /** „Napíšu sám.“ je z návrhu (17b, 20a); nápověda pro čtečku je volba agenta k #184. */
  writeMyself: 'Napíšu sám',
  writeMyselfHint: 'Otevře místnost rovnou s psaním. Na kartu tím neodpovíš.',
  /** Co tah stihl zapsat, než ho řemeslník převzal (#1726); věty pod nadpisem posílá server. */
  done: 'V tahu se stihlo:',
  /** Odkaz na kartu k rozhodnutí, kterou tah založil (#1726); při víc kartách s pořadím. */
  waitingCard: (position: number, count: number) => (count === 1 ? 'Ukázat kartu, která čeká' : `Ukázat kartu, která čeká (${position} z ${count})`),
  /** Místo realizace na kartě (#867), u zakázky termínu i u poptávky: název zakázky a adresa, jak ji dá `roomTexts.site`. */
  jobSite: (job: string, site: string) => `${job}: ${site}`,
  /**
   * Karta poptávky (#1199): mezera v adrese a zápis poptávky jako podklad z rozhovoru, ne výrok Báry.
   * Znění jsou volby agenta, návrh kartu nekreslí; ke kontrole zakladatelem.
   */
  enquiry: {
    noSite: 'Adresa není',
    fromConversation: 'Podklad z rozhovoru',
    open: (text: string) => `Co je otevřené: ${text}`,
  },
  /** Stopa nahrazené otázky, znění z `CONTEXT.md` (Nahrazení otázky). */
  replaced: 'Staženo, nahrazeno novější verzí.',
  answered: (choice: string) => `Tvoje odpověď: ${choice}`,
  /** Karta vyřízená dohodou o samostatnosti (#1819): neodpovídal on, tak se netváří, že ano. Návrh znění, schvaluje zakladatel. */
  byAgreement: 'Schváleno podle dohody.',
  /**
   * Karta, ke které se odpovídá (7j, #1084). Nápověda drží slova návrhu 7j („připne se k tvé odpovědi“),
   * proužek a křížek „připnutou kartu“ neříkají: to je od #650 karta nahoře v rozhovoru. Znění je volba agenta.
   */
  reply: {
    attachHint: 'Připne kartu k tvé odpovědi. Co napíšeš, bude patřit jí.',
    detachHint: 'Pustí kartu z tvé odpovědi.',
    attached: 'Odpovídáš na vybranou kartu.',
    detach: 'Pustit kartu z odpovědi',
  },
  notice: { acknowledge: 'Dobře.' },
  /**
   * Co volba „příště se neptat“ udělá; rozsah říkají tlačítka pod větou (#489, ke schválení zakladatelem). Co která volba
   * ukončí, řekne větou té dohody (#56; zakladatel 25. 12. 2026: „Nechat, karta řekne, co končí (Doporučeno)“).
   */
  allowance: (area: string, ends: readonly { readonly label: string; readonly sentence: string }[] = []) =>
    `Tím návrh schválíš a oblast „${area}“ pak budu vyřizovat bez ptaní a dám ti vědět. ${ends.map(({ label, sentence }) => `„${label}“ ukončí dohodu „${sentence}“ `).join('')}Když to budeš chtít zrušit, řekni mi to.`,
  approval: {
    title: 'Ke schválení',
    approve: 'Schválit',
    decline: 'Ještě ne.',
    /** Zpráva na pokyn proti vlastní dohodě „sama nepiš“ (#2537, schválil zakladatel): ano platí jen pro ni. */
    release: { approve: 'Poslat tuhle', decline: 'Neposílat' },
    /** Karta dohody, která se kříží s jinou (#2470, schválil zakladatel 29. 12. 2026); rod podle parťáka. */
    crossing: { act: assistantSays('Jednej sama', 'Jednej sám'), ask: 'Ptej se dál', decline: 'Zamítnout' },
    forCustomer,
    /** Nadpis návrhu pod slovy zákazníka a co řekne čtečka před nimi: volby agenta k #801, ke kontrole zakladatelem. */
    myReply: 'Moje odpověď',
    customerWrote: 'Zákazník napsal',
    resend: 'Nevím, jestli zpráva došla. Poslat ji znovu?',
    resendAnyway: 'Zpráva neodešla včas. Poslat ji i tak?',
  },
  /** Karta s víc dohodami z jedné věty (#2538, tlačítka schválil zakladatel); věty dohod jsou ze serveru. */
  agreements: {
    sentence: 'Mám se tím řídit?',
    approve: 'Potvrdit',
    decline: 'Ne',
    holds: 'už platí',
    edit: 'Upravit',
    approveChosen: 'Potvrdit vybrané',
    /** Proč potvrdit nejde, řekne čtečka u vypnutého tlačítka (schválil zakladatel 31. 12. 2026). */
    nothingChosen: 'Vyber alespoň jednu část dohody.',
    unanswered: 'Ještě mi chybí tvoje odpověď.',
    /** Na kartě jen při pomalé odezvě, ať neproblikává. */
    recounting: 'Ověřuju, co bude platit…',
  },
  /** Karta termínu od řemeslníka (#1600): jak nazve čas; volby agenta, ke kontrole zakladatelem. */
  appointment: {
    offered: 'Nabízený čas',
    newTime: 'Nový čas',
    previousTime: 'Původní čas',
    cancelledTime: 'Rušený termín',
  },
  /**
   * Karta s přesuny víc termínů (#1611, 26a). Věta je z věty karty na serveru (`CollidingMoves::CARD`, schválil zakladatel
   * 23. 12. 2026) bez výčtu termínů, ten ukáže karta; „Přesunout 2 termíny“ a „navrhnu“ jsou z návrhu 26a, „Teď“
   * a „Napíšu“ z téhož výčtu.
   */
  moves: {
    sentence: (count: number) =>
      `${count === 1 ? 'Přesun termínu z času, který je teď zabraný. Domluvený termín platí' : 'Přesun termínů z času, který je teď zabraný. Domluvené termíny platí'}, dokud zákazník nový nepotvrdí. Ke zprávě doplním, dokdy termín potvrdit. Můžu to poslat?`,
    spoken: (count: string) => `Přesunout ${count}`,
    count: { zero: '', one: 'termín', few: 'termíny', many: 'termínů' },
    now: (time: string) => `Teď ${time}`,
    offered: (time: string) => `navrhnu ${time}`,
    message: (text: string) => `Napíšu: „${text}“`,
  },
  /**
   * Položky dokladu v kartě (#1507, sdílí karta nabídky #1532) a celý náhled po podržení. Zkratky jednotek jsou
   * z `Unit::label()` na serveru; ostatní znění jsou volby agenta, ke kontrole zakladatelem.
   */
  document: {
    line: (quantity: string, unitPrice: string) => `${quantity} × ${unitPrice}`,
    vat: (rate: string) => `DPH ${rate}`,
    estimated: 'sazba je odhad',
    recapBase: (base: string) => `základ ${base}`,
    base: 'Základ',
    vatTotal: 'DPH celkem',
    total: 'Celkem',
    cashRounding: 'Zaokrouhlení',
    preview: 'Celý náhled',
    hidePreview: 'Skrýt náhled',
    previewHint: 'Ukáže v kartě celý náhled dokladu. Jde i podržením položky.',
    nameless: 'zákazníka bez jména',
    unreadable: 'Položky na kartě nejdou přečíst, proto ji teď nejde schválit. Dej mi vědět.',
    /** Nadpis znění zprávy, která po schválení odejde zákazníkovi (#2011); text zprávy je ze serveru. */
    message: 'Zpráva zákazníkovi',
    items: { zero: 'bez položek', one: 'položka', few: 'položky', many: 'položek' },
    units: {
      metre: 'm',
      square_metre: 'm²',
      cubic_metre: 'm³',
      piece: 'ks',
      package: 'bal.',
      hour: 'h',
      day: 'den',
      kilogram: 'kg',
      tonne: 't',
      litre: 'l',
      lump_sum: 'paušál',
      kilometre: 'km',
      set: 'kpl',
      roll: 'role',
    } as Readonly<Record<string, string>>,
  },
  /** Karta „Poslat nabídku?“ (#1532): volby agenta, ke kontrole zakladatelem. */
  quote: {
    spoken: (recipient: string, items: string, payable: string) => `Nabídka pro ${recipient}, ${items}, cena ${payable}`,
    payable: 'Cena nabídky',
    estimatedRate: 'U položky je sazba DPH jen odhad. Než nabídku pošleš, potvrď sazbu.',
  },
  /** Karta „Poslat znovu?“ (#1532): volby agenta, ke kontrole zakladatelem. */
  resendDocument: {
    spoken: (recipient: string, items: string, payable: string) => `Doklad znovu pro ${recipient}, ${items}, částka ${payable}`,
    payable: 'Částka dokladu',
  },
  /** Karta „Vystavit a poslat“ (#1507): volby agenta, ke kontrole zakladatelem. */
  invoice: {
    spoken: (buyer: string, items: string, payable: string) => `Faktura pro ${buyer}, ${items}, k úhradě ${payable}`,
    buyer: 'Komu',
    nameless: 'Zákazník bez jména',
    channel: 'Kudy odejde',
    unsent: 'Neodejde, jen se vystaví',
    /** Důvod, proč faktura bez kanálu neodejde, podle kódu `preview.unsent` (`PortalMessageOutcome` na serveru); neznámý kód má `unsent`. */
    unsentReasons: ({ forms }: Assistant): Readonly<Record<string, string>> => ({ customer_refused: `Neodejde: zákazník nechce zprávy od ${forms.genitive}`, no_contact: 'Neodejde: u zákazníka chybí kontakt' }),
    payment: 'Platba',
    methods: { cash: 'Hotově', cashless: 'Převodem' } as Readonly<Record<string, string>>,
    due: 'Splatnost',
    dueNow: 'Při vystavení',
    dueIn: (days: string) => `${days} od vystavení`,
    days: { zero: '', one: 'den', few: 'dny', many: 'dní' },
    payable: 'K úhradě',
    blocked: 'Co brání vystavení',
    warnings: 'Upozornění',
    ico: 'IČO',
    dic: 'DIČ',
    buyerDetails: 'Odběratel',
    address: 'Adresa',
    bankAccount: 'Bankovní účet',
    account: 'Účet',
    iban: 'IBAN',
    estimatedRate: 'U položky je sazba DPH jen odhad. Než fakturu schválíš, potvrď sazbu.',
    unreadable: 'Náhled faktury tahle verze aplikace neumí přečíst. Aktualizuj aplikaci.',
  },
  /**
   * Přepsání ceny, množství a sazby přímo na kartě dokladu (faktura #1510, nabídka #1536): volby agenta, ke kontrole
   * zakladatelem. `blocked`: položky zapsané, ale doklad teď vystavit ani poslat nejde.
   */
  lines: {
    edit: {
      hint: 'Ťuknutím přepíšeš cenu, množství nebo sazbu.',
      price: 'Cena za jednotku v Kč',
      quantity: 'Množství',
      vat: 'Sazba DPH',
      vatCodes: { standard: 'Základní', reduced: 'Snížená' },
      save: 'Uložit',
      cancel: 'Zrušit',
      invalidPrice: 'Napiš cenu, třeba 350 nebo 350,50.',
      invalidQuantity: 'Napiš množství, třeba 24 nebo 12,5.',
      saved: 'Položky upravené, karta nahrazená novou.',
      conflict: 'Položky se mezitím změnily. Ukazuju aktuální kartu.',
      blocked: (reasons: string) => `Položky upravené, ale schválit to zatím nejde: ${reasons}`,
    },
  },
  /**
   * Potvrzovací list a podpis zařízení (#1784): volby agenta, ke kontrole zakladatelem. Neúspěchy podle
   * stálých kódů podpisu v telefonu (`SigningFailure`) a odmítnutí serveru (#275).
   */
  signature: {
    title: 'Potvrdit a schválit',
    explain: (method: ConfirmationMethod) => `Potvrdíš přesně to, co tu vidíš. Telefon se zeptá na ${confirmationTexts[method].asks}.`,
    confirm: 'Potvrdit a schválit',
    /** Co systém ukáže u dotazu na obličej nebo kód. */
    reason: 'Potvrdit schválení',
    failures: (method: ConfirmationMethod) => ({
      cancelled: 'Potvrzení se nedokončilo, nic neodešlo.',
      unavailable: 'V telefonu to teď potvrdit nejde. Nastav si v něm kód.',
      failed: 'Ověření v telefonu se nepovedlo. Zkus to znovu.',
      missing: 'Potvrzování v telefonu není nastavené, nic neodešlo. Zkontroluj, že máš nastavený kód telefonu, a zkus to znovu.',
      // TODO(#1785): podpis na Androidu.
      unsupported: 'Tohle jde zatím schválit jen na iPhonu, nic neodešlo.',
      unregistered: 'Potvrzování se ještě nenastavilo, nic neodešlo. Zkontroluj připojení a zkus to znovu.',
      signature_required: `Tohle musíš potvrdit ${confirmationTexts[method].by}. Zkus to znovu.`,
      // TODO(#50): obnova klíče v Zařízeních v Účtu; zatím odhlášení smaže starý klíč na serveru (oba texty).
      signing_key_exists: 'Potvrzování v tomhle telefonu přestalo platit, nic neodešlo. Odhlas se a přihlas znovu.',
      rejected_signature: 'Potvrzení z tohohle telefonu neprošlo. Když se to opakuje, odhlas se a přihlas znovu.',
      payload_changed: 'Potvrzení nesedí s návrhem, nic neodešlo. Dej mi vědět.',
    }) satisfies SigningFailureTexts,
  },
  cancelOffer: { note: 'Čeká to na tebe už přes den. Mám to zrušit?', confirm: 'Zruš to.' },
  appointmentRequest: {
    sentence: 'Zákazník chce termín. Potvrdíš mu ho?',
    title: 'Žádost o termín',
    held: 'V kalendáři podrženo jako návrh.',
    confirm: 'Potvrdit',
    propose: 'Jiný čas',
    decline: 'Odmítnout',
  },
  /** Jiný čas podržení, který navrhla Bára (#1073); věta a popisky jsou volby agenta (#1084). */
  appointmentTime: {
    sentence: 'Místo podrženého času navrhuju zákazníkovi jiný. Potvrdíš ho, nebo napíšeš jiný?',
    title: 'Jiný čas',
    held: 'Teď podrženo:',
    proposed: 'Nový čas:',
    missesTravel: 'Podle výpočtu v tomhle čase nestihneš cestu k zákazníkovi nebo od něj.',
    confirm: 'Potvrdit',
  },
  /** Řešení srážky od Báry (#352); popisky jsou volba agenta, celé UX patří do fáze 17. */
  collisionResolution: {
    accept: 'Souhlasím',
    decline: 'Nesouhlasím',
  },
  /**
   * `unnamed`: popisek karty kdo a co chtěl u návrhu bez místnosti, volba agenta k #171. `truncated`:
   * co čtečka řekne za zkrácenou zprávou, rozhodl zakladatel 8. 11. 2026. Věty podle tématu předání
   * (sleva, stížnost, termín práce) jsou volba agenta k #712. `customerWithoutReply`: volba agenta
   * k #171, ke kontrole zakladatelem. Záměrně jen o předané věci: `customer_notified: false` chodí i k odpovědi,
   * která zákazníkovi vedle předání odešla (`ReplyDraft::askAlongside`).
   */
  handoff: {
    sentence: 'Tady si nevím rady a potřebuju tebe.',
    unnamed: 'Od zákazníka',
    truncated: 'Zpráva je zkrácená, celá je v historii.',
    discount: 'Zákazník chce slevu. Dáš mu ji?',
    discountOf: (discount: string) => `Zákazník chce slevu ${discount}. Dáš mu ji?`,
    complaint: 'Zákazník si stěžuje. Tady potřebuju tebe.',
    workDate: 'Zákazník řeší termín práce. Tady potřebuju tebe.',
    payment: 'Zákazník se ozval k platbě. Zaplatil?',
    paymentOf: (number: string, amount: string) => `Zákazník se ozval k platbě faktury ${number}, zbývá ${amount}. Zaplatil?`,
    customerWithoutReply: 'Na tohle ode mě zákazník zatím odpověď nemá.',
  },
  appointmentUnconfirmed: {
    sentence: 'Zákazník termín nepotvrdil. Uvolnit, nebo ještě počkat?',
    title: 'Nepotvrzený termín',
    held: 'V kalendáři zůstává podržený. Když počkáš, lhůta se jednou prodlouží. Když zákazník ani pak nepotvrdí, termín se uvolní sám.',
    release: 'Uvolnit',
    wait: 'Ještě počkat',
  },
  customerNote: {
    sentence: 'Zákazník chce, ať si tohle pamatuju. Zapamatovat, nebo zahodit?',
    /** Poznámka o penězích (#989, zakladatel 11. 11. 2026: „Ano, říct to na kartě“); znění je volba agenta. */
    ownerOnly: 'Je to o penězích, zapamatuju si to jen pro majitele.',
    title: 'Od zákazníka',
    remember: 'Zapamatovat',
    discard: 'Zahodit',
  },
  /** Nabídka z pozorování (#1214): otázka ze S1 kroku 4; podobu karty s důkazem přinese fáze 17. */
  learning: {
    question: 'Mám si to pamatovat pro příště?',
    rule: (sentence: string) => `Dohoda: „${sentence}“`,
    replaces: (sentence: string) => `Nahradí dohodu „${sentence}“`,
    discard: 'Ne',
  },
  accessOffer: {
    allow: 'Povolit',
    notNow: 'Teď ne',
    /** Zamítnutí systémem telefonu: přístup se neudělil, tlačítko vede do nastavení telefonu. */
    denied: ({ forms }: Assistant) => `Telefon oprávnění nedal, takže ${forms.dative} přístup zatím dát nemůžu. Povolit ho můžeš v nastavení telefonu.`,
    openSettings: 'Otevřít nastavení',
  },
  /** Zpráva z čísla, které je jen v kontaktech telefonu (#238); věta je stejná jako na serveru (`PhoneContactContent`). Schválil zakladatel 23. 12. 2026. */
  phoneContact: {
    sentence: (phone: string) => `Z čísla ${phone} mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?`,
    note: 'Zprávu zatím nikdo nečetl ani na ni neodpověděl. Když je to zákazník, založím s ním rozhovor i s tou zprávou. Soukromou zprávu smažu a další z toho čísla už nepřijmu.',
    customer: 'Je to zákazník',
    private: 'Je to soukromé',
  },
  weekendReminders: {
    /** Schválil zakladatel 31. 12. 2026; rod podle parťáka. */
    sentence: assistantSays('O víkendu zákazníkům sama nepíšu. Platí to i pro připomínky termínů?', 'O víkendu zákazníkům sám nepíšu. Platí to i pro připomínky termínů?'),
    allow: 'Připomínky dovolím.',
    keep: 'Platí i pro ně.',
  },
  initiatedLimit: {
    sentence: (date: string, limit: number, assistant: Assistant) => `Strop zpráv zákazníkovi (${limit} za den) byl ${date} plný, další jsem ${inAssistantGender(notSent, assistant)}.`,
    question: 'Poslat ji i tak?',
    recipient: (accusative: string) => `Pro ${accusative}`,
    /** Popisek a co za ním stojí samo (jméno bez tvaru, kanál): tečka je pro oko, čtečka dostane čárku. */
    forCustomerWith: (detail: string) => ({ title: `${forCustomer} · ${detail}`, spoken: `${forCustomer}, ${detail}` }),
    sendAnyway: 'Poslat i tak',
    doNotSend: 'Neposílat',
  },
};
