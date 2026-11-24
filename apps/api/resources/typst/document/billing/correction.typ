// Blok opravy pod údaji dokladu (§ 45 ZDPH, #1451): který doklad se opravuje a proč. Ukáže se, jen když
// ho data mají (`PrintedDocument`: opravný doklad); šablona se podle typu dokladu nevětví. Rozdíl základu
// a daně jsou součty opravného dokladu dole. Dlouhý důvod (až 1 000 znaků) se zalomí, i uprostřed slova,
// které je širší než strana.
#import "../parts/theme.typ": *

#let correction(data) = if data.correction != none {
  v(gutter)
  block(width: 100%, layout(region => {
    caption("Oprava dokladu")
    v(6pt, weak: true)
    text(weight: 700, data.correction.reference)
    v(6pt, weak: true)
    text(fill: muted)[Důvod opravy: ]
    // Důvod píše řemeslník: tiskne se, jak ho napsal, a slovo širší než strana se zalomí (review #1451).
    as-written(data.correction.reason, width: region.width)
  }))
}
