import { roomTexts } from '@/room/roomTexts';

/** Texty rozhovoru na jednom místě. TODO(#457): jméno parťáka z API. */
export const conversationTexts = {
  assistantName: roomTexts.assistantName,
  drawer: 'Šuplík',
  loading: 'Načítám rozhovor',
  retry: 'Zkusit znovu',
  stillSending: roomTexts.composer.stillSending,
  /** Přemýšlení (#705, návrh 35): nápověda čtečky je volba agenta, návrh ji nemá. */
  thinking: {
    now: 'Bára přemýšlí',
    took: (durationMs: number) => `Přemýšlela ${Math.max(1, Math.round(durationMs / 1000))} s`,
    showHint: 'Ukáže, nad čím přemýšlela.',
  },
  /** Připnutá karta (#650): znění je volba agenta, návrh chybí (#652). */
  pinnedCard: {
    more: (count: number) => `Celkem na tebe čeká ${count}.`,
    hint: 'Sjede ke kartě v rozhovoru.',
  },
};
