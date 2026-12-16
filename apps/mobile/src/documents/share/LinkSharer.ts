/**
 * Nabídne telefonu odkaz ke sdílení: systémový share sheet (#2038). Port, ať hook jde vyzkoušet bez
 * nativních modulů; v aplikaci `nativeLinkSharer`.
 */
export type LinkSharer = {
  share: (url: string) => Promise<void>;
};
