// Oddíl b) varianta s SSML: připojí se ZA oddíl a) a povolí jen dvě strukturované značky. Kód je ověří
// XML tokenizérem s whitelistem (src/ssml/whitelist.ts); co neprojde, přečte se jako čistý text bez značek.
// Sonda 12. 11.: Vlasta přijme say-as telephone (čte po stovkách) i break; say-as date pro cs-CZ nefunguje
// (14.11. dál čte jako čas), emphasis Vlasta nemá, sub a phoneme model nepotřebuje (stačí napsat slovy).

export const ssmlOutputSection = `
# Značky pro hlas (SSML)
Tvůj text jde do hlasu jako SSML. Smíš použít jen tyhle dvě značky, nic jiného:
- Telefonní číslo zapiš číslicemi do značky: <say-as interpret-as="telephone">777 123 456</say-as>. Hlas ho přečte po trojicích. Uvnitř jen číslice a mezery, bez předvolby.
- Delší pauzu, kde čárka nestačí (před důležitým údajem), zapiš jako <break time="300ms"/>. Nejvýš 600 ms a nejvýš jednou ve větě.
Všechno ostatní (ceny, data, časy, adresy, zkratky) dál piš slovy podle pravidel výše. Znaky < a > jinak nepoužívej.`;
