import type { ComponentType } from 'react';
import type { AskBarInput } from '@/ui/bar/askBarProps';
import { ListeningGlow, NoGlow } from './glow/ListeningGlow';
import { HoldToTalkBar } from './holdToTalk/HoldToTalkBar';
import { IdleBar } from './idle/IdleBar';
import { LevelBar } from './level/LevelBar';
import { ListeningBar } from './listening/ListeningBar';

/**
 * Stav hlasu v liště: co lišta ukáže, co je za ní (prosvícení spodku při nahrávání) a co
 * ohlásí čtečka, když stav začne. Stejné ohlášení po sobě zazní jen jednou. Stavy nahrávání
 * nic neohlašují: „Poslouchám“ zazní už při stisku mikrofonu (`recordingAnnouncement`).
 */
export type VoiceState = {
  readonly Bar: ComponentType<AskBarInput>;
  readonly Backdrop: ComponentType;
  readonly announcement: string | null;
};

/**
 * Registr stavů hlasu z návrhu „Hlas · nahrávání“: klid, 1 Poslouchám, 2 Hlasitost, 3 Drž
 * a mluv, 4 Rozumím. U Rozumím se přepis stane bublinou v rozhovoru (#425), lišta je zase
 * v klidu a rámeček zhasne. Ohlášení jsou slova stavů z návrhu. Lišta se podle stavu
 * nevětví; nový stav = nový modul a záznam tady.
 */
export const voiceStates = {
  idle: { Bar: IdleBar, Backdrop: NoGlow, announcement: null },
  listening: { Bar: ListeningBar, Backdrop: ListeningGlow, announcement: null },
  level: { Bar: LevelBar, Backdrop: ListeningGlow, announcement: null },
  holdToTalk: { Bar: HoldToTalkBar, Backdrop: ListeningGlow, announcement: null },
  understood: { Bar: IdleBar, Backdrop: NoGlow, announcement: 'Rozumím' },
} as const satisfies Record<string, VoiceState>;

export type VoiceStateName = keyof typeof voiceStates;

export const voiceStateNames = Object.keys(voiceStates) as VoiceStateName[];
