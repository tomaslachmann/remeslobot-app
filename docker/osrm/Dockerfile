# Verzi předává docker-compose jako build argument; bez něj build selže, takže `latest` neprojde.
ARG OSRM_VERSION
FROM ghcr.io/project-osrm/osrm-backend:${OSRM_VERSION}

# Verze je součástí značky hotového grafu (build-graph.sh).
ARG OSRM_VERSION
ENV OSRM_VERSION=${OSRM_VERSION}

# Obraz OSRM nemá nástroj na stažení extraktu ani healthcheck, proto curl.

RUN apt-get update \
  && apt-get install -y --no-install-recommends ca-certificates curl \
  && rm -rf /var/lib/apt/lists/*

COPY build-graph.sh /usr/local/bin/build-graph.sh
