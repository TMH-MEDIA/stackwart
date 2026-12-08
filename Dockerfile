# syntax=docker/dockerfile:1

# Network steps of the build: the two base images (Docker Hub: composer, php), composer
# (packagist.org, GitHub archives) and apk (Alpine mirrors). The two package steps are
# retried, because a flaky connection should not cost a whole build. If pulling a base image
# fails with "tls: bad record MAC", see README -> Troubleshooting.

# --- PHP dependencies (no dev tools in the final image) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN for try in 1 2 3; do \
        composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress && exit 0; \
        echo "composer install failed (try $try of 3), retrying ..." >&2; sleep 5; \
    done; exit 1
COPY src ./src
RUN composer dump-autoload --optimize --no-dev

# --- the tool: nginx + php-fpm in one container ---
FROM php:8.3-fpm-alpine

RUN for try in 1 2 3; do \
        apk add --no-cache nginx && break; \
        echo "apk add failed (try $try of 3), retrying ..." >&2; sleep 5; \
    done; \
    command -v nginx >/dev/null \
    && mkdir -p /run/nginx /opt/stackwart

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY public ./public
COPY templates ./templates
COPY bin ./bin
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-stackwart.conf
COPY docker/config.default.yaml /opt/stackwart/config.default.yaml
COPY secrets.env.example /opt/stackwart/secrets.env.example
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# config.yaml and secrets.env live in /config (a folder on the host, see docker-compose.example.yml),
# the database in /data, backups in /backups
# optional: docker build --build-arg STACKWART_COMMIT=$(git rev-parse --short HEAD) - shows up in the diagnostic report
ARG STACKWART_COMMIT=""
ENV CONFIG_PATH=/config/config.yaml \
    SECRETS_FILE=/config/secrets.env \
    STACKWART_COMMIT=${STACKWART_COMMIT}
VOLUME ["/config", "/data", "/backups"]
EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["dashboard"]
