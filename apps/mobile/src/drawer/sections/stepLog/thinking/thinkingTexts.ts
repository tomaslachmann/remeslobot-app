import { assistantSays, type Assistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

/** Věta, která na parťákovi nezávisí. */
const anyone = (text: string): ByAssistant => () => text;

/**
 * Texty deníku o myšlení parťáka (#197): proč se ozval a proč mlčel. Hlídač není jiný aktér, je to pořád Bára,
 * takže věty mluví o ní, v jejím rodě (#457). Slova jsou ke stálým hodnotám z API (druh podnětu, důvod
 * rozhodnutí, druh subjektu); hodnota, kterou aplikace nezná, má obecná slova. Volby agenta k #197.
 */
export const thinkingTexts = {
  /** Co parťáka k zamyšlení přivedlo, podle druhu podnětu; stojí za tím, jak krok dopadl („navrhla · něco se změnilo“). */
  cues: {
    event: anyone('něco se změnilo'),
    timer: anyone('vypršela lhůta'),
    revisit: assistantSays('chtěla se podívat znovu', 'chtěl se podívat znovu'),
    clock: anyone('při poradě'),
  },
  /** Dohoda, podle které krok vznikl. */
  agreement: (sentence: string) => `podle dohody „${sentence}“`,
  /** Řádek dne: „Zvažovala 6×, mlčela 4×“. */
  silentDay: (considered: number, silent: number, assistant: Assistant) =>
    assistantSays(`Zvažovala ${considered}×, mlčela ${silent}×`, `Zvažoval ${considered}×, mlčel ${silent}×`)(assistant),
  /** Co ťuknutí na řádek dne udělá; stojí vpravo v řádku. */
  expand: 'Rozbalit',
  collapse: 'Sbalit',
  /** Proč mlčel, podle důvodu rozhodnutí. */
  reasons: {
    nothing_new: anyone('nic nového'),
    already_handled: anyone('už je to vyřízené'),
    waiting_for_customer: anyone('čeká se na zákazníka'),
    waiting_for_tradesman: anyone('čeká se na tebe'),
    outside_hours: anyone('je mimo pracovní dobu'),
    agreement_forbids: anyone('dohoda to nedovoluje'),
    no_decision: assistantSays('nerozhodla se', 'nerozhodl se'),
    other: anyone('jiný důvod'),
  },
  unknownReason: anyone('jiný důvod'),
  /** Nad čím zvažoval, když subjekt nemá člověka se jménem. */
  subjects: { room: 'Zákazník bez jména', job: 'Zakázka', company: 'Celá firma' },
  unknownSubject: 'Něco jiného',
  /** „podívá se znovu v úterý 10. listopadu v 9:00“ za důvodem odkladu. */
  revisit: (day: string, clock: string) => `podívá se znovu ${day} v ${clock}`,
};
