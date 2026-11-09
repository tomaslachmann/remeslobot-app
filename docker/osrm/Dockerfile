# Obraz OSRM nemá nástroj na stažení extraktu ani healthcheck, proto curl.
FROM ghcr.io/project-osrm/osrm-backend:v26.11.0-debian

RUN apt-get update \
  && apt-get install -y --no-install-recommends ca-certificates curl \
  && rm -rf /var/lib/apt/lists/*

COPY build-graph.sh /usr/local/bin/build-graph.sh
