# Image staví jen z tohoto souboru (žádné COPY z kontextu). Jeho otisk je tag image
# v docker-compose.yml, sdílený všemi checkouty a worktree (#188). Build s jiným otiskem selže
# (poslední krok), aby změněný Dockerfile nepřepsal image pod starým tagem ostatním worktree.
FROM php:8.5-cli

# poppler-utils: `pdftotext` čte Báře text PDF (#2284), testy čtou vyrenderované PDF dokladu (#1448).
# xz-utils: rozbalení Typstu níž.
# Převod nahraných obrázků na JPEG pro PDF (#1961, schválil zakladatel 12. 12. 2026): `heif-dec` z libheif-examples
# dekóduje HEIC z iPhonu, rozšíření gd (JPEG, PNG, WebP) zmenší a zakóduje výsledek. Bez doporučených balíčků
# (kodéry x265 a aom převod nepotřebuje, jen dekodér libde265).
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libpq-dev libicu-dev libzip-dev poppler-utils xz-utils \
    libheif-examples libjpeg62-turbo-dev libpng-dev libwebp-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql intl zip bcmath pcntl gd \
 && rm -rf /var/lib/apt/lists/*

# Typst renderuje PDF/A-3 dokladů (#272, #1448): statická binárka z GitHub Releases pro architekturu
# obrazu, ověřená součtem z release. Verzi a součty čte odsud i CI (`.github/workflows/ci.yml`),
# jediný zdroj je tady.
ARG TYPST_VERSION=0.15.1
ARG TYPST_SHA256_AMD64=a6d077d0a95eed5a2eba715b2dae06be954f624ccbf85758a03f389ded33118c
ARG TYPST_SHA256_ARM64=5aa8d74a3d906e60ea12a66ac2f37f8eef1b14cbad7182a745e393a10c23dcee
ARG TARGETARCH
RUN case "$TARGETARCH" in \
      amd64) target=x86_64-unknown-linux-musl; sum="$TYPST_SHA256_AMD64" ;; \
      arm64) target=aarch64-unknown-linux-musl; sum="$TYPST_SHA256_ARM64" ;; \
      *) echo "Typst pro architekturu $TARGETARCH tu není."; exit 1 ;; \
    esac \
 && curl -fsSL -o /tmp/typst.tar.xz "https://github.com/typst/typst/releases/download/v$TYPST_VERSION/typst-$target.tar.xz" \
 && echo "$sum  /tmp/typst.tar.xz" | sha256sum -c - \
 && tar -xJf /tmp/typst.tar.xz -C /tmp \
 && install -m 0755 "/tmp/typst-$target/typst" /usr/local/bin/typst \
 && rm -rf /tmp/typst.tar.xz "/tmp/typst-$target" \
 && typst --version | grep -qx "typst $TYPST_VERSION.*"

# Pandoc čte Báře Word a Excel (#2284, závislost schválil zakladatel 23. 12. 2026): statická binárka z GitHub Releases ověřená
# součtem z release, verze 3.14 z 12. 11. 2026. Verzi a součty čte odsud i CI, jako u Typstu.
ARG PANDOC_VERSION=3.14
ARG PANDOC_SHA256_AMD64=c5f4720cdefb3f7bdc5d07202ef579feef0d1370773c873804dd8fdaa8c4f1b8
ARG PANDOC_SHA256_ARM64=c692f3d78a415741bbbac4cdbbbe26fa7edca1f43d2301b982fbf4009cc8cf7f
RUN case "$TARGETARCH" in \
      amd64) sum="$PANDOC_SHA256_AMD64" ;; \
      arm64) sum="$PANDOC_SHA256_ARM64" ;; \
      *) echo "Pandoc pro architekturu $TARGETARCH tu není."; exit 1 ;; \
    esac \
 && curl -fsSL -o /tmp/pandoc.tar.gz "https://github.com/jgm/pandoc/releases/download/$PANDOC_VERSION/pandoc-$PANDOC_VERSION-linux-$TARGETARCH.tar.gz" \
 && echo "$sum  /tmp/pandoc.tar.gz" | sha256sum -c - \
 && tar -xzf /tmp/pandoc.tar.gz -C /usr/local/bin --strip-components=2 --no-same-owner --wildcards '*/bin/pandoc' \
 && rm /tmp/pandoc.tar.gz \
 && pandoc --version | grep -qx "pandoc $PANDOC_VERSION"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Opcache i pro CLI (#188): testy, artisan a workery. Kód je připojený z hostitele a mění se,
# proto opcache změnu souboru ověří při každém načtení (validate_timestamps, revalidate_freq=0).
RUN printf '%s\n' opcache.enable_cli=1 opcache.validate_timestamps=1 opcache.revalidate_freq=0 \
    > /usr/local/etc/php/conf.d/opcache-cli.ini

# Stopa výjimky bez argumentů volání (#237): obraz nemá php.ini, takže by výchozí PHP do logu
# zapsalo i hodnoty argumentů, tedy telefonní čísla odesílatelů a texty zpráv.
RUN printf '%s\n' zend.exception_ignore_args=On > /usr/local/etc/php/conf.d/exception-args.ini

# Nahrávání souborů (#504): obraz nemá php.ini, takže by výchozí PHP pustilo jen 2 MB na soubor
# a 8 MB na požadavek. Fotka z telefonu má víc; strop obrázku je 20 MB (`ContentPolicy`), tady
# s rezervou na větu a obal požadavku. Co je nad, odmítne aplikace jako `file_too_large`.
RUN printf '%s\n' upload_max_filesize=25M post_max_size=26M > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /app

# Otisk z docker-compose.yml (build.args), stejný jako tag image.
ARG DOCKERFILE_SHA256
RUN --mount=type=bind,source=Dockerfile,target=/tmp/Dockerfile \
    actual="$(sha256sum /tmp/Dockerfile | cut -c1-12)"; \
    [ "$actual" = "$DOCKERFILE_SHA256" ] || { echo "apps/api/Dockerfile se změnil: v docker-compose.yml nastav tag image i DOCKERFILE_SHA256 na $actual."; exit 1; }
