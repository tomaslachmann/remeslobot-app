// Název nahrávky `NN-prostredi-zarizeni-mluvci-pokus.wav`, např. `02-hluk-iphone-m1-p1.wav` (návod ve skriptech).
export type Recording = { number: string; environment: string; device: string; speaker: string; attempt: number };

export const ENVIRONMENTS = ['ticho', 'hluk', 'auto', 'ozvena'] as const;

export function parseRecordingName(path: string): Recording {
  const base = path.split('/').pop()!.replace(/\.[^.]+$/, '');
  const match = /^(\d\d)-(ticho|hluk|auto|ozvena)-([a-z0-9]+)-(m\d+)-p(\d+)$/.exec(base);
  if (match === null) throw new Error(`Název ${base} neodpovídá NN-prostredi-zarizeni-mluvci-pokus (např. 02-hluk-iphone-m1-p1)`);
  return { number: match[1]!, environment: match[2]!, device: match[3]!, speaker: match[4]!, attempt: Number(match[5]) };
}
