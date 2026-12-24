import { roomTexts } from '@/room/roomTexts';
import { gendered } from '@/text/byGender';
import { inAssistantGender, type Assistant } from '@/ui/identity/assistant/assistantIdentity';

/** Parťák přemýšlel: sloveso v jeho rodě (#457); rod je z API, ze jména se neodvozuje. */
const thought = gendered('přemýšlela', 'přemýšlel');
const thoughtCapital = gendered('Přemýšlela', 'Přemýšlel');

/** Texty rozhovoru na jednom místě. Jméno a rod parťáka jsou z API (#457, `useAssistant`). */
export const conversationTexts = {
  drawer: 'Šuplík',
  loading: 'Načítám rozhovor',
  retry: 'Zkusit znovu',
  stillSending: roomTexts.composer.stillSending,
  /** Místo po zprávě smazané výmazem zákazníka (#1569); znění rozhodl zakladatel 24. 12. 2026. */
  erased: 'Smazáno s údaji zákazníka.',
  /** Přemýšlení (#705, návrh 35): nápověda čtečky je volba agenta, návrh ji nemá. */
  thinking: {
    now: ({ name }: Assistant) => `${name} přemýšlí`,
    took: (durationMs: number, assistant: Assistant) => `${inAssistantGender(thoughtCapital, assistant)} ${Math.max(1, Math.round(durationMs / 1000))} s`,
    showHint: (assistant: Assistant) => `Ukáže, nad čím ${inAssistantGender(thought, assistant)}.`,
  },
  /** Připnutá karta (#650): znění je volba agenta, návrh chybí (#652). */
  pinnedCard: {
    more: (count: number) => `Celkem na tebe čeká ${count}.`,
    hint: 'Sjede ke kartě v rozhovoru.',
  },
};
