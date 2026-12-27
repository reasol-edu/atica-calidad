# ── Etapa 1: construcción de dependencias y assets ────────────────────────────
FROM dunglas/frankenphp:php8.6-alpine AS builder

RUN apk add --no-cache git

RUN install-php-extensions \
    gd \
    intl \
    opcache \
    pdo_pgsql \
    pdo_sqlite \
    zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Instalar dependencias PHP sin scripts para aprovechar la caché de capas
COPY composer.json composer.lock symfony.lock ./
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-autoloader \
    --prefer-dist \
    --no-interaction

COPY . .

RUN composer dump-autoload \
    --optimize \
    --no-dev \
    --classmap-authoritative

# Compilar assets
ENV APP_ENV=prod
ENV APP_DEBUG=0
ENV DATABASE_URL="sqlite:////tmp/ci-build.db"
ENV APP_SECRET="build-placeholder-secret-00000000"

RUN php bin/console importmap:install
RUN php bin/console tailwind:build --minify
RUN php bin/console asset-map:compile

# ── Etapa 2: imagen de producción ────────────────────────────────────────────
FROM dunglas/frankenphp:php8.6-alpine AS production

# pcntl: sin ella el worker no se entera de que Docker le pide parar y lo mata a medio trabajo.
RUN install-php-extensions \
    gd \
    intl \
    opcache \
    pcntl \
    pdo_pgsql \
    pdo_sqlite \
    zip

# OCR opcional de los documentos escaneados (Ajustes → Documentos → «Leer el texto de los documentos escaneados»): Tesseract
# con los idiomas español e inglés, y poppler-utils para convertir las páginas de un PDF en imagen. Unos 90 MB; sin activar el
# ajuste no se ejecutan.
RUN apk add --no-cache tesseract-ocr tesseract-ocr-data-spa tesseract-ocr-data-eng poppler-utils

COPY docker/php.ini /usr/local/etc/php/conf.d/99-app.ini

WORKDIR /app

COPY --from=builder /app /app

# Limpiar artefactos del build (var/ se monta como volumen en tiempo de ejecución)
RUN rm -rf var/ && mkdir -p var/cache var/log

COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

ENV APP_ENV=prod
ENV APP_DEBUG=0
ENV SERVER_NAME=":80"

VOLUME /app/var

ENTRYPOINT ["/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
