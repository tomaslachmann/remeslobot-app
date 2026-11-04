/**
 * Tvar koule z návrhu („Identita“, `obOrb`): přechod přesahuje kouli o 35 % na každou stranu
 * (`inset: -35%`), je rozmazaný o osminu průměru (nejméně 3 b) a světlo je kruh se středem
 * na 34 % / 28 %, který zmizí ve 46 % vzdálenosti k nejvzdálenějšímu rohu.
 */
export function orbGeometry(diameter: number) {
  const overhang = diameter * 0.35;
  const [lightX, lightY] = [0.34, 0.28];
  const farthestCorner = Math.hypot(1 - lightX, 1 - lightY);

  return {
    overhang,
    ringSize: diameter + 2 * overhang,
    blur: Math.max(3, diameter / 8),
    light: { cx: diameter * lightX, cy: diameter * lightY, r: diameter * farthestCorner * 0.46 },
  };
}

/** Výseč kruhu se středem `center` jako cesta SVG (úhly ve stupních od dvanácti po směru hodin). */
export function wedgePath(center: number, radius: number, from: number, to: number): string {
  const point = (angle: number) => {
    const radians = ((angle - 90) * Math.PI) / 180;

    return `${center + radius * Math.cos(radians)} ${center + radius * Math.sin(radians)}`;
  };

  return `M ${center} ${center} L ${point(from)} A ${radius} ${radius} 0 0 1 ${point(to)} Z`;
}
