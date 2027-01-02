import { allowanceLabels, autonomyAreas } from '@/text/autonomyAreas';
import type { components } from '@remeslobot/contracts';
import type { IdempotencyHeader } from '@/api/idempotency/RequestKey';
import type { ReaderGender } from '@/session/useReaderGender';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import type { QuietContent } from '@/ui/conversation/widget/kinds/quiet/quietKind';

/** Návrh, který čeká na řemeslníka (`OpenProposal` z kontraktu); druh je `type`. */
export type OpenProposal = components['schemas']['OpenProposal'];

export type ProposalType = OpenProposal['type'];

export type ProposalOf<Type extends ProposalType> = Extract<OpenProposal, { type: Type }>;

/**
 * Kdo a co chtěl (`customer_message` z výpisu, #645): zákazník a text jeho poslední zprávy. Text je
 * od zákazníka, ukazuje se jen jako text. Ve výpisu chybí, když na zprávu návrh neodkazuje.
 */
export type CustomerMessage = NonNullable<OpenProposal['customer_message']>;

/** Odpověď přesně v tvaru volby z `answer_options`. */
export type ProposalAnswer = components['schemas']['JsonObject'];

/**
 * Kam volba jde: jeden návrh, odpověď a potvrzení zrušení. Neúspěch vyhodí `Rejection`. Odpověď
 * s `signed` nese otisk obsahu a podpis zařízení (#1784); systém se před ní zeptá na obličej nebo kód.
 */
export type ProposalTarget = {
  readonly answer: (answer: ProposalAnswer, key: IdempotencyHeader, options?: { readonly signed: true }) => Promise<unknown>;
  readonly confirmCancel: (key: IdempotencyHeader) => Promise<unknown>;
};

/**
 * Jedna volba pod návrhem: popisek a co odešle. Klíč idempotence drží `useProposals`. `answer` je odpověď jako data
 * (stopa vyřízené karty podle ní pozná, kterou volbu server uložil); `send` ji posílá, jiná než `answer` odejít nesmí.
 * Volba bez `answer` (zrušení nabídky) není odpověď.
 */
export type ProposalChoice = {
  readonly label: string;
  readonly answer?: ProposalAnswer;
  /** Věta, která po volbě v rozhovoru zůstane místo „Tvoje odpověď: …“ (odložená zpráva, #2550). */
  readonly outcome?: string;
  readonly send: (target: ProposalTarget, key: IdempotencyHeader) => Promise<unknown>;
};

/** Dohoda `sentence`, kterou volba „příště se neptat“ s popiskem `label` ukončí. */
export type AllowanceEnd = { readonly label: string; readonly sentence: string };

/**
 * Hlavní akce pod kartou; `signed`: před odesláním potvrzovací list a podpis zařízení (#1784). `unavailable`: proč
 * schválit teď nejde (#1507); tlačítko je vypnuté a čtečka ten důvod řekne, karta ho ukazuje sama.
 */
export type ProposalApproval = ProposalChoice & { readonly signed?: true; readonly unavailable?: string; readonly allowance?: { readonly area: string; readonly choices: readonly ProposalChoice[]; readonly ends: readonly AllowanceEnd[] } };

/** Rám návrhu: karta widgetu, nebo tichá varianta. */
export type ProposalWidget = { readonly kind: 'card'; readonly content: CardContent } | { readonly kind: 'quiet'; readonly content: QuietContent };

/**
 * Tlačítko pod hlášením, že odpověď neprošla (#1635): ukáže se jen pod hlášením s přesně tímhle textem, takže ho
 * neukáže výpadek spojení ani jiná chyba. Karta nabídky přístupu tak po zamítnutí systémem vede do nastavení telefonu.
 */
export type FailureAction = { readonly message: string; readonly label: string; readonly open: () => void };

/**
 * Jak návrh vypadá v rozhovoru (návrh 7j, 9a, 28a): věta Báry, pod ní karta s obsahem a pod kartou
 * nanejvýš jedno schválení a odpovědi jako bubliny. Bez karty (9a, otázka větou) jsou pod větou
 * jen odpovědi.
 */
export type ProposalFace = {
  readonly sentence?: string;
  /** Věta navíc pod větou Báry (nabídka zrušení). */
  readonly note?: string;
  /** Věta těsně nad tlačítky a věta pod nimi (kdy zpráva odejde, #2550). */
  readonly beforeChoices?: string;
  readonly afterChoices?: string;
  /** Číslo (E.164), pod kterým karta ukáže jméno z kontaktů telefonu (#238): server ho nezná, z telefonu neodejde. */
  readonly contactPhone?: string;
  /** Co tah stihl zapsat, než ho řemeslník převzal (#1726): hotové věty od serveru, každá na svém řádku. */
  readonly done?: readonly string[];
  /** Karty k rozhodnutí, na které návrh odkazuje (#1726): id návrhů; ťuknutí k nim sjede v rozhovoru. */
  readonly cards?: readonly string[];
  /** Schválení pošle zákazníkovi zprávu (#1038): karta pak u zákazníka se zákazem kontaktu upozorní, že od řemeslníka odejde. */
  readonly toCustomer?: boolean;
  readonly failureAction?: FailureAction;
  readonly replies: readonly ProposalChoice[];
} & ({ readonly widget: ProposalWidget; readonly approval?: ProposalApproval } | { readonly widget?: undefined; readonly approval?: undefined });

/**
 * Modul druhu návrhu: z návrhu složí, jak vypadá; co říká o tom, kdo čte, je v jeho rodě `reader`
 * (#992), a co o parťákovi, má jeho jméno a rod z `assistant` (#457). `null`: obsah, který tahle verze aplikace nezná (novější server), karta se přeskočí.
 * Nový druh = nový modul a záznam v `conversationProposals`, rozhovor se podle druhu nevětví.
 */
export type ProposalModule<Type extends ProposalType> = (proposal: ProposalOf<Type>, reader: ReaderGender, assistant: Assistant) => ProposalFace | null;

/** Volba, která odešle přesně `answer`: definice odpovědi je jedna a `send` ji bere z pole `answer`. */
const answerChoice = (label: string, answer: ProposalAnswer, outcome?: string): ProposalChoice => ({ label, answer, ...(outcome === undefined ? {} : { outcome }), send: (target, key) => target.answer(answer, key) });

/** Stejná hodnota pole odpovědi, i když je to seznam nebo objekt (odpovědi na střety dohod, #2538); na pořadí klíčů nezáleží. */
function sameValue(one: unknown, other: unknown): boolean {
  if (one === other) return true;
  if (typeof one !== 'object' || typeof other !== 'object' || one === null || other === null || Array.isArray(one) !== Array.isArray(other)) return false;
  const [mine, theirs] = [Object.entries(one), new Map(Object.entries(other))];

  return mine.length === theirs.size && mine.every(([key, value]) => theirs.has(key) && sameValue(value, theirs.get(key)));
}

/** Je `said` přesně odpověď `answer` (stejná pole se stejnými hodnotami)? Prázdná odpověď není žádná volba. */
export function sameAnswer(answer: ProposalAnswer | undefined, said: Readonly<Record<string, unknown>>): boolean {
  const sent = Object.entries(answer ?? {});

  return sent.length > 0 && sent.length === Object.keys(said).length && sent.every(([key, value]) => sameValue(said[key], value));
}

/**
 * Volby z `answer_options`: odpověď se posílá přesně tak, jak přišla. `labelOf` vrátí `undefined`
 * u volby, kterou aplikace nezná (novější server), ta se neukáže. První volba, která splní `isPrimary`, je
 * schválení, další (jiný čas odeslání, #2550) jsou mezi odpověďmi. Povolení (`allow`) se nabídne jen u odpovědi, která je
 * bez něj přesně schválením: s jiným časem by pod stejným popiskem poslalo něco jiného. `outcomeOf`: věta po volbě.
 */
export function choicesFrom(
  options: readonly ProposalAnswer[],
  labelOf: (answer: ProposalAnswer) => string | undefined,
  isPrimary: (answer: ProposalAnswer) => boolean = () => false,
  outcomeOf: (answer: ProposalAnswer) => string | undefined = () => undefined,
): { readonly approval?: ProposalApproval; readonly replies: readonly ProposalChoice[] } {
  const choice = (answer: ProposalAnswer): ProposalChoice[] => {
    const label = labelOf(answer);

    return label === undefined ? [] : [answerChoice(label, answer, outcomeOf(answer))];
  };
  // Rozšířená odpověď nikdy nesmí být obyčejným potvrzením ani bublinou, ani když přijde první.
  const plain = options.filter((answer) => !('allow' in answer));
  const approval = plain.filter(isPrimary).flatMap(choice)[0];
  const replies = plain.flatMap(choice).filter(({ answer }) => answer !== approval?.answer);
  if (!approval) return { replies };

  const choices: ProposalChoice[] = [];
  const ends: AllowanceEnd[] = [];
  let area: string | undefined;
  for (const answer of options) {
    const { allow, ...base } = answer;
    if (!sameAnswer(approval.answer, base) || !allow || typeof allow !== 'object' || !('area' in allow) || !('for' in allow)) continue;
    if (typeof allow.area !== 'string' || !Object.hasOwn(autonomyAreas, allow.area)) continue;
    const name = autonomyAreas[allow.area];
    if (!name || (area && area !== name)) continue;
    if (allow.for !== 'customer' && allow.for !== 'everyone') continue;
    area = name;
    const label = allowanceLabels[allow.for];
    choices.push(answerChoice(label, answer, outcomeOf(base)));
    if ('ends' in allow && Array.isArray(allow.ends)) ends.push(...allow.ends.filter((sentence) => typeof sentence === 'string').map((sentence) => ({ label, sentence })));
  }

  return { approval: area ? { ...approval, allowance: { area, choices, ends } } : approval, replies };
}

/**
 * Hotová odpověď vlastními slovy: popisek je zároveň text, který odejde v poli `field`
 * (`free_text_field` z výpisu), třeba `{"text": "Dobře."}`.
 */
export const writtenChoice = (field: string, text: string): ProposalChoice => answerChoice(text, { [field]: text });
