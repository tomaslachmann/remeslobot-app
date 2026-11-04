import { baraColors, orbColors } from './bara';
import { emberPlaces } from './ember';

/**
 * Záře widgetu při příchodu (návrh `brGlow`, vrchol animace): tenký teplý lem
 * `0 0 0 1.5px rgba(255,150,110,.45)` a růžová záře `0 18px 50px rgba(244,111,160,.22)`
 * v růžové z prstence koule. Je to Žár, proto jde jen přes `emberPlaces.widgetArrival`
 * (rozhodnutí manažera k #425 podle Q9).
 */
export const arrivalGlow = [
  { offsetX: 0, offsetY: 0, blurRadius: 0, spreadDistance: 1.5, color: emberPlaces.widgetArrival(baraColors.arrivalLining, 0.45) },
  { offsetX: 0, offsetY: 18, blurRadius: 50, color: emberPlaces.widgetArrival(orbColors.ring[2], 0.22) },
];
