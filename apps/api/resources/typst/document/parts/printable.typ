// Data tištěného dokumentu s textem jen ze znaků, které písma z repa mají. PDF/A-3b znak bez tvaru v písmu nepovolí,
// takže by jediná fajfka, emotikona nebo jméno v azbuce zastavily celé PDF. Technická úprava znaků (Unicode), ne práce
// s jazykem.
//
// Které znaky písma mají, neví šablona, ale písma sama: rozsahy z nich při každém renderu přečte `FontCoverage`
// a renderer je uloží do `characters.txt`.
#let uncovered = regex("[^\n" + read("../characters.txt") + "]")

// Zaškrtávátka, která písmo nemá, mají v něm podobný znak se stejným významem (rozhodnutí zakladatele 23. 12. 2026).
#let lookalikes = (
  (regex("[\u{2610}\u{25FB}\u{25FD}\u{2B1C}]"), "\u{25A1}"),
  (regex("[\u{2611}\u{2705}\u{2713}\u{2714}]"), "\u{221A}"),
  (regex("[\u{2612}\u{274C}\u{2715}-\u{2718}]"), "\u{D7}"),
  ("\u{2011}", "-"),
  ("\u{202F}", "\u{A0}"),
  (regex("[\t\u{1680}\u{2000}-\u{200A}\u{205F}\u{3000}]"), " "),
  (regex("\r\n?|[\u{2028}\u{2029}]"), "\n"),
)

// Neviditelné znaky, samostatná diakritika (po složení do NFC) a odstíny emotikon.
#let invisible = regex("[\\p{Cf}\\p{M}\u{1F3FB}-\u{1F3FF}]|[\\p{Cc}&&[^\n]]")

// Hodnota z `data.json` i s vnořenými poli; znak, který vytisknout nejde, nahradí viditelný otazník.
#let printable(value) = if type(value) == str {
  let text = lookalikes.fold(value.normalize(), (text, pair) => text.replace(..pair))
  text.replace(invisible, "").replace(uncovered, "?")
} else if type(value) == array {
  value.map(printable)
} else if type(value) == dictionary {
  value.pairs().map(((key, inner)) => (key, printable(inner))).to-dict()
} else { value }

// Jediné místo, kde šablony čtou data. Přílohy (ISDOC, obrázky) se nemění; QR Platba je SVG jen z ASCII, které písma mají.
#let data = printable(json("../data.json"))
