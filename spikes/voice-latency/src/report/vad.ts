// Jednoduchý energetický detektor řeči nad nahrávkou: rámce 20 ms, práh nad šumem kanálu,
// slučování krátkých pauz. Stačí na hrubé „kdy kdo mluví“ v nahrávce hovoru.
export type Segment = { start: number; end: number };

export type VadOptions = { mergeGapMs: number; minSpeechMs: number; marginDb: number; floorDb: number };

export const defaultVad: VadOptions = { mergeGapMs: 350, minSpeechMs: 150, marginDb: 15, floorDb: -50 };

export function speechSegments(samples: Float32Array, sampleRate: number, options: VadOptions = defaultVad): Segment[] {
  const frame = Math.round(sampleRate * 0.02);
  const levels: number[] = [];
  for (let offset = 0; offset + frame <= samples.length; offset += frame) {
    let sum = 0;
    for (let i = offset; i < offset + frame; i++) sum += samples[i]! * samples[i]!;
    levels.push(10 * Math.log10(sum / frame + 1e-12));
  }
  const sorted = [...levels].sort((a, b) => a - b);
  const noise = sorted[Math.floor(sorted.length * 0.1)] ?? -120;
  const threshold = Math.max(noise + options.marginDb, options.floorDb);

  const raw: Segment[] = [];
  levels.forEach((level, index) => {
    if (level < threshold) return;
    const start = index * 0.02;
    const last = raw.at(-1);
    if (last !== undefined && start - last.end <= options.mergeGapMs / 1000) last.end = start + 0.02;
    else raw.push({ start, end: start + 0.02 });
  });
  return raw.filter((segment) => (segment.end - segment.start) * 1000 >= options.minSpeechMs);
}
