/** Číslo česky s desetinnou čárkou („2,5“, „12,5“, „20“); zaokrouhlení dělá volající. */
export const decimalComma = (value: number): string => String(value).replace('.', ',');
