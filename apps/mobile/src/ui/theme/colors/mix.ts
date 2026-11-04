import { channelsToHex, hexAlpha, hexChannels } from './hex';

/**
 * Barva v podílu `share` (0–1) cesty od `from` k `to`, míchaná v sRGB s předem vynásobenou
 * průhledností jako přechod v prohlížeči: průhledná barva neobarví sousední. Dvě krycí barvy
 * dají `#rrggbb`, jinak `#rrggbbaa`.
 */
export function mixHex(from: string, to: string, share: number): string {
  const [fromAlpha, toAlpha] = [hexAlpha(from), hexAlpha(to)];
  const alpha = fromAlpha + (toAlpha - fromAlpha) * share;
  const target = hexChannels(to);
  const channels = hexChannels(from).map((channel, place) =>
    alpha > 0
      ? (channel * fromAlpha + (target[place] * toAlpha - channel * fromAlpha) * share) / alpha
      : channel + (target[place] - channel) * share,
  );

  return channelsToHex(alpha < 1 ? [...channels, alpha * 255] : channels);
}
