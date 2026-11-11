// Skutečná latence z nahrávky: mezera mezi koncem řeči volajícího a začátkem odpovědi Báry.
// Kanál Báry = ten, kde řeč začíná nejdřív (pozdrav z NCCO). Pozdrav se do mezer nepočítá.
import { readFileSync } from 'node:fs';
import { channelSamples, parseWav } from '../audio/wav.ts';
import { speechSegments, type Segment } from './vad.ts';

export type RecordingGaps = { file: string; baraChannel: number | null; gapsMs: number[]; note: string };

export function recordingGaps(file: string): RecordingGaps {
  const wav = parseWav(readFileSync(file));
  if (wav.channels < 2) return { file, baraChannel: null, gapsMs: [], note: `nahrávka má ${wav.channels} kanál, chybí split` };
  const channels: [Segment[], Segment[]] = [0, 1].map((channel) => speechSegments(channelSamples(wav, channel), wav.sampleRate)) as [Segment[], Segment[]];
  const firstStart = (segments: Segment[]) => segments[0]?.start ?? Number.POSITIVE_INFINITY;
  const bara = firstStart(channels[0]) <= firstStart(channels[1]) ? 0 : 1;
  // Věta Báry má uvnitř pauzy; slučuje se delší mezera než u volajícího.
  const baraSegments = speechSegments(channelSamples(wav, bara), wav.sampleRate, {
    mergeGapMs: 700,
    minSpeechMs: 200,
    marginDb: 15,
    floorDb: -50,
  });
  const caller = channels[bara === 0 ? 1 : 0];

  const gaps: number[] = [];
  for (let index = 1; index < baraSegments.length; index++) {
    const onset = baraSegments[index]!.start;
    const previous = baraSegments[index - 1]!.start;
    const callerEnd = Math.max(
      ...caller.filter((segment) => segment.end <= onset && segment.start >= previous).map((segment) => segment.end),
    );
    if (Number.isFinite(callerEnd)) gaps.push(Math.round((onset - callerEnd) * 1000));
  }
  const note = `kanál Báry ${bara + 1}, úseků Báry ${baraSegments.length}, volajícího ${caller.length}, ${wav.sampleRate} Hz`;
  return { file, baraChannel: bara, gapsMs: gaps, note };
}
