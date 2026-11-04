import { baraColors } from './bara';
import { baseColors, controlColors } from './base';
import { statusColors } from './status';

/** Barvy po rolích z návrhu 8a. Barvy lidí dává `personColor`, ne výčet jmen. */
export const colors = { ...baseColors, ...controlColors, bara: baraColors, status: statusColors } as const;
