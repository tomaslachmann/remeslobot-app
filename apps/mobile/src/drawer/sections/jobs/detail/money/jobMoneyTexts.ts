/**
 * Texty peněz zakázky (#1526, návrh 25b): dlaždice „Nabídka“ a „Zaplaceno“ v detailu zakázky, malými písmeny i řádka
 * na kartě zakázky a v kapitole člověka (`jobMoneyLine.ts`). Částky i stav nabídky jsou ze serveru
 * (`money`, #293), aplikace nic nepočítá. Názvy dlaždic jsou z návrhu, „bez částky“ je volba agenta
 * a schvaluje ji zakladatel. Slovo stavu nabídky tu není: je to slovo odznaku z `quoteBadge`, stejné jako v dokladech.
 */
export const jobMoneyTexts = {
  quote: 'Nabídka',
  paid: 'Zaplaceno',
  /** Odeslaná nabídka, jejíž verze nemá částku. */
  noAmount: 'bez částky',
};
