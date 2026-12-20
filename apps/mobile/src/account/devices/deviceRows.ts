import { calendarDay, shortDate } from '@/time/calendar/calendarDates';
import { deviceTexts as texts } from './deviceTexts';
import type { OwnDevice } from './useDevices';

/** Jeden řádek seznamu zařízení: název, poslední použití a jestli jde odhlásit. */
export type DeviceRow = {
  readonly device: OwnDevice;
  readonly name: string;
  /** „Naposledy použito dnes 14:02“, nebo „Odhlášené“ u zařízení bez přihlášení. */
  readonly lastUsed: string;
  readonly current: boolean;
  /** Cizí zařízení s platným přihlášením; vlastní telefon se odhlašuje dole, odhlášené nemá co odhlásit. */
  readonly signable: boolean;
};

const pad = (value: number) => String(value).padStart(2, '0');
const localDate = (at: Date) => `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}`;
const clock = (at: Date) => `${at.getHours()}:${pad(at.getMinutes())}`;

/** Čas v místním pásmu telefonu: „dnes 14:02“, „včera 9:15“, jinak „17. 12. 9:15“. Server posílá UTC. */
export function whenOf(instant: string, now: Date): string {
  const at = new Date(instant);
  const day = localDate(at);
  const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
  const label = day === localDate(now) ? texts.today : day === localDate(yesterday) ? texts.yesterday : shortDate(calendarDay(day));

  return `${label} ${clock(at)}`;
}

/**
 * Řádky seznamu v pořadí ze serveru (od nejnovějšího přihlášení). `last_used_at` je `null` u zařízení bez
 * přihlášení: přihlášení vzniká s poslední použitím, takže bez něj žádný token není.
 */
export function deviceRows(devices: readonly OwnDevice[], now: Date): DeviceRow[] {
  return devices.map((device) => ({
    device,
    name: Object.hasOwn(texts.platforms, device.platform) ? (texts.platforms[device.platform] ?? texts.unknownPlatform) : texts.unknownPlatform,
    lastUsed: device.last_used_at === null ? texts.signedOutDevice : texts.lastUsed(whenOf(device.last_used_at, now)),
    current: device.current,
    signable: !device.current && device.last_used_at !== null,
  }));
}
