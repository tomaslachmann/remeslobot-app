/** Zkratky dnů v týdnu od neděle, v pořadí `Date.getDay()` („út 9:38“, „po“ nad kalendářem). */
export const weekdaysShort = ['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'] as const;

/** Zkratky dnů od pondělí, jak je návrh píše nad týdnem a měsícem. */
export const weekdaysFromMonday = [...weekdaysShort.slice(1), weekdaysShort[0]] as const;
