// Data tištěného dokumentu s textem jen ze znaků, které písma z repa mají. PDF/A-3b znak bez tvaru v písmu nepovolí,
// takže by jediná fajfka nebo emotikona zastavila celé PDF. Technická úprava znaků (Unicode), ne práce
// s jazykem.
//
// Které znaky písma mají, neví šablona, ale písma sama: rozsahy z nich při každém renderu přečte `FontCoverage`
// a renderer je uloží do `characters.txt`.
#let uncovered = regex("[^\n" + read("../characters.txt") + "]")

// Znaky, které se tisknou vždy podobným znakem se stejným významem, i kdyby je některé písmo mělo: dokument tak vypadá
// stejně bez ohledu na písma. Zaškrtávátka, fajfku a křížek rozhodl zakladatel 23. 12. 2026. Řecké mí (U+03BC) vypadá jako
// znak mikro, který písmo má, a značka průměru jako Ø. Zvláštní mezery, spojovník a konce řádků mají běžnou podobu.
#let lookalikes = (
  (regex("[\u{2610}\u{25FB}\u{25FD}\u{2B1C}]"), "\u{25A1}"),
  (regex("[\u{2611}\u{2705}\u{2713}\u{2714}]"), "\u{221A}"),
  (regex("[\u{2612}\u{274C}\u{2715}-\u{2718}]"), "\u{D7}"),
  ("\u{3BC}", "\u{B5}"),
  ("\u{2300}", "\u{D8}"),
  ("\u{2011}", "-"),
  ("\u{202F}", "\u{A0}"),
  (regex("[\t\u{1680}\u{2000}-\u{200A}\u{205F}\u{3000}]"), " "),
  (regex("\r\n?|[\u{2028}\u{2029}]"), "\n"),
)

// Písmena písem, která bez samostatných znamének nebo spojování nejsou úplná (dévanágarí a další). `invisible` znaménka maže,
// takže by z jména tiše zbylo jiné slovo; otazník je poznat. Celá písmena má po složení do NFC jen latinka, azbuka a řečtina.
// Rozhoduje se podle písma znaku, ne podle toho, co umí soubor písma, proto platí i pro písma přidaná později.
#let incomplete = regex("[\\p{L}&&[^\\p{Latin}\\p{Cyrillic}\\p{Greek}\\p{Common}]]")

// Neviditelné znaky, samostatná diakritika (po složení do NFC) a odstíny emotikon.
#let invisible = regex("[\\p{Cf}\\p{M}\u{1F3FB}-\u{1F3FF}]|[\\p{Cc}&&[^\n]]")

// Hodnota z `data.json` i s vnořenými poli; znak, který vytisknout nejde, nahradí viditelný otazník.
#let printable(value) = if type(value) == str {
  let text = lookalikes.fold(value.normalize(), (text, pair) => text.replace(..pair))
  text.replace(incomplete, "?").replace(invisible, "").replace(uncovered, "?")
} else if type(value) == array {
  value.map(printable)
} else if type(value) == dictionary {
  value.pairs().map(((key, inner)) => (key, printable(inner))).to-dict()
} else { value }

// Jediné místo, kde šablony čtou data. Přílohy (ISDOC, obrázky) se nemění; QR Platba je SVG jen z ASCII, které písma mají.
#let data = printable(json("../data.json"))
