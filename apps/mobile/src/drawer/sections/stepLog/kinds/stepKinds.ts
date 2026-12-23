import type { SegmentOption } from '@/ui/controls/segment/Segment';
import { useAssistant, type Assistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { stepLogTexts } from '../stepLogTexts';
import type { StepKind } from '../useSteps';

/** Podoba řádku deníku z registru `stepLogKinds`: krok, který platí, nebo zahozený (přeškrtnutý). */
export type StepForm = 'taken' | 'discarded';

/** Druh kroku v deníku (CONTEXT: Krok): podoba řádku a druhý řádek z toho, jak krok dopadl (`detail`). */
export type StepKindModule = { readonly form: StepForm; readonly origin: (detail: string | null, assistant: Assistant) => string };

/**
 * Registr druhů kroku (`StepKind` z kontraktu): udělala, navrhla, zahodila. Druh s `label` je volba
 * přepínače za „Vše“ v pořadí registru; druh bez něj je vidět jen ve „Vše“. Nový druh v kontraktu =
 * nový záznam tady (typ to vynutí).
 */
const stepKinds: { readonly [Kind in StepKind]: StepKindModule & { readonly label?: ByAssistant } } = {
  did: { ...stepLogTexts.kinds.did, form: 'taken' },
  proposed: { ...stepLogTexts.kinds.proposed, form: 'taken' },
  discarded: { ...stepLogTexts.kinds.discarded, form: 'discarded' },
};

/** Druh, který aplikace ještě nezná (novější server): obyčejný řádek, nic nespadne. */
const unknownKind: StepKindModule = { form: 'taken', origin: stepLogTexts.unknownKind };

const isStepKind = (value: string): value is StepKind => Object.hasOwn(stepKinds, value);

/** Druh kroku podle hodnoty ze serveru. */
export const stepKindOf = (kind: string): StepKindModule => (isStepKind(kind) ? stepKinds[kind] : unknownKind);

/** Pohled přihrádky „Vše“: výpis bez filtru druhu. */
const ALL = 'all';

/** Volby přepínače přihrádky (návrh 11h): „Vše / Odeslala / Zahodila“, slovesa v rodě parťáka (#457). */
export const stepViewOptions = (assistant: Assistant): readonly SegmentOption<string>[] => [
  { value: ALL, label: stepLogTexts.all },
  ...Object.entries(stepKinds).flatMap(([value, { label }]) => (label === undefined ? [] : [{ value, label: label(assistant) }])),
];

/** Volby přepínače pro parťáka firmy; hodnoty a pořadí se mezi rendery nemění. */
export const useStepViewOptions = (): readonly SegmentOption<string>[] => stepViewOptions(useAssistant());

/** Filtr výpisu ze zvoleného pohledu: druh kroku, nebo `null` = všechny. */
export const stepFilterOf = (view: string | null): StepKind | null => (view !== null && isStepKind(view) ? view : null);
