# BillCraft Pro - Universal Production Container (PHP 8.3 + Apache)
# Works out of the box on Railway, Render, Fly.io, Google Cloud Run,
# DigitalOcean App Platform, AWS ECS/App Runner, Azure Container Apps,
# Coolify, Dokploy, and any Docker VPS.
# Shared Apache/cPanel/LiteSpeed hosts ignore this file and use .htaccess directly.
FROM php:8.3-apache

# System CA bundle for TLS MySQL connections (Aiven, TiDB Cloud, AWS RDS, Azure, etc.)
# plus required PHP extensions (pdo_mysql, opcache, apcu).
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql opcache; \
    apt-get install -y --no-install-recommends $PHPIZE_DEPS; \
    pecl install apcu; \
    docker-php-ext-enable apcu; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

# Enable Apache modules used by .htaccess
RUN a2enmod rewrite deflate expires headers

# Harden Apache and allow .htaccess overrides (single source of truth with cPanel/Apache)
RUN { \
        echo 'ServerTokens Prod'; \
        echo 'ServerSignature Off'; \
        echo '<Directory /var/www/html>'; \
        echo '    Options -Indexes +FollowSymLinks'; \
        echo '    AllowOverride All'; \
        echo '    Require all granted'; \
        echo '</Directory>'; \
        echo '<DirectoryMatch "^/var/www/html/(?:bill/training|bill/rw|tools|tests|docker|BillCraft-AI-(?:Backup|Keys)[^/]*)(?:/|$)">'; \
        echo '    Require all denied'; \
        echo '</DirectoryMatch>'; \
    } > /etc/apache2/conf-available/billcraft.conf \
    && a2enconf billcraft

# Production PHP config (OPcache + APCu + 32MB JSON request limits matching api.php)
COPY docker/php.ini /usr/local/etc/php/conf.d/99-billcraft.ini

# Dynamic PORT entrypoint (supports $PORT injected by Railway, Render, Cloud Run, Fly.io, etc.)
COPY docker/entrypoint.sh /usr/local/bin/bc-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/bc-entrypoint.sh && chmod 755 /usr/local/bin/bc-entrypoint.sh

WORKDIR /var/www/html
COPY . /var/www/html

# Ensure code is readable by www-data without allowing runtime writes to app source,
# and remove container build helper files from webroot.
RUN rm -rf /var/www/html/docker \
    && chown -R root:root /var/www/html \
    && find /var/www/html -type d -exec chmod 755 {} + \
    && find /var/www/html -type f -exec chmod 644 {} +

ENV PORT=8080
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:".(getenv("PORT")?:"8080")."/index.html")===false?1:0);'

ENTRYPOINT ["/usr/local/bin/bc-entrypoint.sh"]
CMD ["apache2-foreground"]
