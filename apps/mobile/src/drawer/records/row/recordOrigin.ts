import type { Href } from 'expo-router';

/** Název parametru adresy detailu, který nese, odkud se detail otevřel. */
export const ORIGIN_PARAM = 'from';

/** Odkud se detail záznamu otevřel, když ne ze své přihrádky: z výsledku hledání, z přihrádky Peníze, z detailu zakázky, nebo z rozhovoru (#280). */
export const RECORD_ORIGINS = ['search', 'money', 'job', 'conversation'] as const;
export type RecordOrigin = (typeof RECORD_ORIGINS)[number];

/** Původ z parametru adresy; hodnota, kterou aplikace nezná (odkaz zvenku), původ nemá. */
export const originOf = (value: string | undefined): RecordOrigin | undefined => RECORD_ORIGINS.find((origin) => origin === value);

/** Adresa `href` s původem navíc; podle druhu záznamu se tu nic nevětví, přibude jen parametr. */
export function withOrigin(href: Href, origin: RecordOrigin): Href {
  if (typeof href === 'string') return `${href}${href.includes('?') ? '&' : '?'}${ORIGIN_PARAM}=${origin}` as Href;

  return { ...href, params: { ...href.params, [ORIGIN_PARAM]: origin } } as Href;
}
