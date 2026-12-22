import { Platform } from 'react-native';
import { contactRouteOf } from '@/links/external/contactRoutes';

/** Odkaz, který otevře mapy s adresou: Apple Mapy na iPhonu, jinak aplikace pro `geo:` (Mapy Google, Mapy.cz). Adresa je text zákazníka, proto se celá zakóduje. */
export const navigationHref = (address: string): string => (Platform.OS === 'ios' ? `https://maps.apple.com/?q=${encodeURIComponent(address)}` : `geo:0,0?q=${encodeURIComponent(address)}`);

/** Odkaz, který otevře volání na číslo; stejná cesta jako v detailu člověka (bez mezer). */
export const callHref = (phone: string): string => contactRouteOf('phone')?.href(phone) ?? `tel:${phone}`;
