import { roomTexts } from '@/room/roomTexts';

/** Texty rozhovoru na jednom místě. TODO(#457): jméno parťáka z API. */
export const conversationTexts = {
  assistantName: roomTexts.assistantName,
  drawer: 'Šuplík',
  loading: 'Načítám rozhovor',
  retry: 'Zkusit znovu',
  stillSending: roomTexts.composer.stillSending,
  /** Připnutá karta (#650): znění je volba agenta, návrh chybí (#652). */
  pinnedCard: {
    more: (count: number) => `Celkem na tebe čeká ${count}.`,
    hint: 'Sjede ke kartě v rozhovoru.',
  },
};
