import type { ViewStyle } from 'react-native';
import type { FillColor, LineColor } from '../../theme';

/** Okraj prvku: barva a šířka. */
export type Outline = { readonly line: LineColor; readonly width: number };

/** Podklad a okraj prvku v jednom stavu; podklad `null` je průhledný (odkaz bez plochy). */
export type FrameLook = { readonly background: FillColor | null; readonly outline: Outline | null };

/** Vnitřní odsazení obsahu od vnější hrany prvku, okraj v něm už je započtený. */
export type FramePadding = { readonly horizontal?: number; readonly start?: number; readonly end?: number };

/**
 * Podklad, okraj a odsazení rámu tlačítka, volby i pole. V React Native okraj patří do rozměru
 * prvku, proto se odsazení zmenší o šířku okraje: silnější okraj při stisku, u aktivního pole
 * nebo u nezapnuté volby tak nepohne obsahem ani šířkou prvku (návrh kreslí okraj jako
 * vnitřní stín, který rozvržení nemění).
 */
export function frameStyle({ background, outline }: FrameLook, padding: FramePadding = {}): ViewStyle {
  const width = outline?.width ?? 0;
  const inset = (value: number | undefined) => (value === undefined ? undefined : value - width);

  return {
    backgroundColor: background ?? undefined,
    borderWidth: width,
    borderColor: outline?.line,
    paddingHorizontal: inset(padding.horizontal),
    paddingStart: inset(padding.start),
    paddingEnd: inset(padding.end),
  };
}
