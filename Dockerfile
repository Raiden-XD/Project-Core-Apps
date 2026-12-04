# FrankenPHP (PHP + Caddy) — cara resmi Vercel menjalankan PHP (Container Runtime, beta).
# PHP 8.4 = versi yang dipakai panduan resmi Vercel. Aplikasi ini diuji di PHP 8.3; setelah online, uji login dan upload.
FROM dunglas/frankenphp:1-php8.4-alpine

WORKDIR /app

# Aplikasi memakai mysqli; mbstring, fileinfo, session, json sudah bawaan image.
RUN install-php-extensions mysqli \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY Caddyfile /etc/caddy/Caddyfile
COPY . /app

# PORT harus sama dengan port yang dirutekan Vercel (default 80).
ENV PORT=80 \
    SESSION_DRIVER=db

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
