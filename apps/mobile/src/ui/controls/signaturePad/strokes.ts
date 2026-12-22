/** Bod tahu v souřadnicích plochy podpisu (body obrazovky od levého horního rohu). */
export type StrokePoint = { readonly x: number; readonly y: number };

/** Jeden tah prstem od dotyku po zvednutí. */
export type Stroke = readonly StrokePoint[];

/** Podpis: tahy a rozměr plochy, na které vznikly (podle něj se převádí na obrázek). */
export type Signature = { readonly width: number; readonly height: number; readonly strokes: readonly Stroke[] };

/** Tloušťka čáry podpisu v bodech obrazovky; stejnou má obrázek podpisu. */
export const STROKE_WIDTH = 3;

/** Prázdná plocha: nic na ní není. */
export const emptySignature: Signature = { width: 0, height: 0, strokes: [] };

/** Kolik bodů obrazovky musí tahy dohromady měřit, aby to byl podpis, a ne ťuknutí s chvěním prstu. */
const SHORTEST_INK = 20;

const lengthOf = (stroke: Stroke): number => stroke.reduce((sum, point, index) => sum + (index === 0 ? 0 : Math.hypot(point.x - stroke[index - 1].x, point.y - stroke[index - 1].y)), 0);

/** Je na ploše podpis? Ťuknutí ani chvění prstu na místě podpis není, a bez rozměru plochy ho nejde převést na obrázek. */
export const hasInk = ({ width, height, strokes }: Signature): boolean => width > 0 && height > 0 && strokes.reduce((sum, stroke) => sum + lengthOf(stroke), 0) >= SHORTEST_INK;

const rounded = (value: number) => Math.round(value * 10) / 10;

/** Tah jako cesta SVG; tečka je čára nulové délky, kterou zakulacený konec nakreslí jako bod. */
export function strokePath(stroke: Stroke): string {
  const [first, ...rest] = stroke;
  if (first === undefined) return '';
  const start = `M${rounded(first.x)} ${rounded(first.y)}`;

  return rest.length === 0 ? `${start}l0 0` : `${start}${rest.map((point) => `L${rounded(point.x)} ${rounded(point.y)}`).join('')}`;
}
