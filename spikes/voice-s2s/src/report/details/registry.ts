// Detaily hovoru podle režimu (moduly v registru, report se podle režimu nevětví).
import type { Row } from '../../../../voice-latency/src/report/load.ts';
import { brainDetails } from './brain/brain-details.ts';
import { liveDetails } from './live/live-details.ts';
import { voiceDetails } from './voice/voice-details.ts';

export type Details = (rows: readonly Row[]) => string[];

const details: Record<string, Details> = { live: liveDetails, 'live-oai': liveDetails, brain: brainDetails, voice: voiceDetails };

export const detailsFor = (mode: string): Details => details[mode] ?? (() => []);
