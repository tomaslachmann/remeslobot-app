/**
 * Texty dlaždic „Nabídka“ a „Zaplaceno“ v detailu zakázky (#1526, návrh 25b). Částky i stav nabídky jsou ze serveru
 * (`money`, #293), aplikace nic nepočítá. Názvy dlaždic jsou z návrhu; slova stavu a „bez částky“ jsou volba agenta,
 * schvaluje zakladatel.
 */
export const jobMoneyTexts = {
  quote: 'Nabídka',
  paid: 'Zaplaceno',
  /** Odeslaná nabídka, jejíž verze nemá částku. */
  noAmount: 'bez částky',
  /** Stav nabídky, jak ji vidí zákazník (`quote.state`); stav, který aplikace nezná (novější server), slovo nemá. */
  state: {
    sent: 'čeká na zákazníka',
    accepted: 'přijatá',
    declined: 'odmítnutá',
    withdrawn: 'stažená',
    expired: 'po platnosti',
    lapsed: 'po platnosti',
  } as Readonly<Record<string, string>>,
};
