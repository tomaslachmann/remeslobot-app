#!/bin/sh
# Mapa pro OSRM (#817): stáhne extrakt ČR z Geofabriku a postaví graf pro auto (MLD). Běží
# jednou; hotový graf poznává podle značky s verzí OSRM, takže přerušené stavění i nová verze
# (její formát grafu může být jiný) postaví graf znovu. Název grafu sdílí se službou `osrm`
# v docker-compose.
set -eu

pbf_url="https://download.geofabrik.de/europe/czech-republic-latest.osm.pbf"
pbf="czech-republic-latest.osm.pbf"
graph="czech-republic-latest.osrm"
ready=".graph-ready-$OSRM_VERSION"

cd /data

if [ -f "$ready" ]; then
  echo "[osrm] graf je hotový"
  exit 0
fi

rm -f .graph-ready-*

if [ ! -f "$pbf" ]; then
  echo "[osrm] stahuji $pbf_url"
  curl -L --fail --retry 3 --retry-delay 2 -o "$pbf.tmp" "$pbf_url"
  mv "$pbf.tmp" "$pbf"
fi

osrm-extract -p /opt/car.lua "$pbf"
osrm-partition "$graph"
osrm-customize "$graph"

# Extrakt je potřeba jen pro stavění; obnova mapy stahuje nový.
rm -f "$pbf"
touch "$ready"
echo "[osrm] graf je hotový"
