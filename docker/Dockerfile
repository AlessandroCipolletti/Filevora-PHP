ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli-bookworm

# Everything the full test profile needs lives in this image, so the host needs only Docker:
# PHP extensions (GD with WebP, PostgreSQL, MySQL, pcntl for the detached worker), ffmpeg and
# ffprobe for video and audio encoding, poppler for PDF page images, qpdf for PDF merge/split.
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/install-php-extensions

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg poppler-utils qpdf ghostscript git unzip ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions gd pcntl pdo_pgsql pdo_mysql zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY entrypoint.sh /usr/local/bin/filevora-entrypoint
RUN chmod +x /usr/local/bin/filevora-entrypoint \
    && echo "memory_limit=1G" > "$PHP_INI_DIR/conf.d/zz-filevora.ini"

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/composer \
    COMPOSER_NO_INTERACTION=1

WORKDIR /app
ENTRYPOINT ["filevora-entrypoint"]
CMD ["composer", "test"]
