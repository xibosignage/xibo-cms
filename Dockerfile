# Multi-stage build
# Stage 1
# Run composer
FROM composer as composer
COPY ./composer.json /app
COPY ./composer.lock /app

RUN composer install --no-interaction --no-dev --optimize-autoloader

# Tidy up
# remove non-required vendor files
WORKDIR /app/vendor
RUN find -type d -name '.git' -exec rm -r {} + && \
    find -path ./twig/twig/lib/Twig -prune -type d -name 'Test' -exec rm -r {} + && \
    find -type d -name 'tests' -depth -exec rm -r {} + && \
    find -type d -name 'benchmarks' -depth -exec rm -r {} + && \
    find -type d -name 'smoketests' -depth -exec rm -r {} + && \
    find -type d -name 'demo' -depth -exec rm -r {} + && \
    find -type d -name 'doc' -depth -exec rm -r {} + && \
    find -type d -name 'docs' -depth -exec rm -r {} + && \
    find -type d -name 'examples' -depth -exec rm -r {} + && \
    find -type f -name 'phpunit.xml' -exec rm -r {} + && \
    find -type f -name '*.md' -exec rm -r {} + && \
    test -d /app/vendor/james-heinrich/getid3/helperapps && \
    rm -rf /app/vendor/james-heinrich/getid3/helperapps


# Stage 2
# Run webpack
FROM node:22 AS webpack
WORKDIR /app

# Copy package.json and the webpack config file
COPY webpack.config.js .
COPY package.json .
COPY package-lock.json .

# Install npm packages
RUN npm install

# Copy ui folder
COPY ./ui ./ui

# Copy modules source folder
COPY ./modules/src ./modules/src
COPY ./modules/vendor ./modules/vendor

# Build webpack
RUN npm run publish


# Stage 3
# Build the React app
FROM node:22 AS vite
WORKDIR /app/frontend

# Copy package.json and the webpack config file
COPY frontend/package.json .
COPY frontend/package-lock.json .

# Install npm packages
RUN npm install

# Copy ui folder
COPY ./frontend .

# Copy the gettext .mo files — convertMoToJson.ts (run via the build script) reads
# them from ../../locale to generate the React language packs.
COPY locale /app/locale

# Build
RUN npm run build

# Stage 3b
# The signed capability matrix, verified and baked at build. The CMS runs on this copy unless it
# fetches a newer one at runtime. A separate stage so the main image never needs sodium or
# allow_url_fopen for it.
FROM php:8.4-cli-alpine AS capability-matrix
ARG CAPABILITY_MATRIX_URL=""
ARG CAPABILITY_MATRIX=optional
# Changes on every build, so a new matrix is never served from the layer cache (an ARG in scope
# is part of the RUN cache key whether or not the command reads it).
ARG CAPABILITY_MATRIX_CACHE_BUST=""
COPY scripts/capability-matrix/ /build/
RUN mkdir -p /out \
    && CAPABILITY_MATRIX_URL="$CAPABILITY_MATRIX_URL" CAPABILITY_MATRIX="$CAPABILITY_MATRIX" \
    php /build/bake.php /out

# Stage 4
# SBOM context
# package.json/package-lock.json (root and frontend) are removed from the
# final image below, so the resolved manifests are collected here — as
# actually installed during the webpack/vite stages, not just as committed —
# for the build pipeline to scan separately when generating the SBOM.
FROM scratch AS sbom-context
COPY --from=webpack /app/package.json /app/package-lock.json /js/
COPY --from=vite /app/frontend/package.json /app/frontend/package-lock.json /js/frontend/

# Stage 5
# Build the CMS container
FROM debian:trixie-slim
MAINTAINER Xibo Signage <support@xibosignage.com>
LABEL org.opencontainers.image.authors="support@xibosignage.com"

# Pass a unique value (e.g. the CI run id) to force fresh apt layers rather than reusing the build cache.
# Declared before the first RUN so every following RUN is invalidated when it changes.
ARG APT_CACHE_BUST=static

# Install apache, PHP, and supplimentary programs.
RUN apt update && \
    apt install -y lsb-release ca-certificates curl && \
    rm -rf /var/lib/apt/lists/* && \
    ln -fs /usr/share/zoneinfo/Etc/UTC /etc/localtime

# Add sury.org PHP Repository
RUN curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg && \
    sh -c 'echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list'

RUN LC_ALL=C.UTF-8 DEBIAN_FRONTEND=noninteractive apt update && apt upgrade -y && apt install -y \
    tar \
    bash \
    curl \
    apache2 \
    libapache2-mod-xsendfile \
    netcat-openbsd \
    iputils-ping \
    php8.4 \
    libapache2-mod-php8.4 \
    php8.4-gd \
    php8.4-dom \
    php8.4-pdo \
    php8.4-zip \
    php8.4-mysql \
    php8.4-gettext \
    php8.4-soap \
    php8.4-iconv \
    php8.4-curl \
    php8.4-ctype \
    php8.4-fileinfo \
    php8.4-xml \
    php8.4-simplexml \
    php8.4-mbstring \
    php8.4-memcached \
    php8.4-phar \
    php8.4-opcache \
    php8.4-mongodb \
    tzdata \
    msmtp \
    openssl \
    cron \
    default-mysql-client \
    && dpkg-reconfigure --frontend noninteractive tzdata \
    && rm -rf /var/lib/apt/lists/*

RUN update-alternatives --set php /usr/bin/php8.4

# Enable Apache module
RUN a2enmod rewrite \
    && a2enmod headers \
    && a2enmod proxy \
    && a2enmod proxy_http \
    && a2enmod proxy_wstunnel

# Add all necessary config files in one layer
ADD docker/ /

# Update the PHP.ini file
RUN sed -i "s/error_reporting = .*$/error_reporting = E_ERROR | E_WARNING | E_PARSE/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/session.gc_probability = .*$/session.gc_probability = 1/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/session.gc_divisor = .*$/session.gc_divisor = 100/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/allow_url_fopen = .*$/allow_url_fopen = Off/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/expose_php = .*$/expose_php = Off/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/^;\?max_input_nesting_level = .*$/max_input_nesting_level = 4/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/^;\?session.upload_progress.enabled = .*$/session.upload_progress.enabled = Off/" /etc/php/8.4/apache2/php.ini && \
    sed -i "s/error_reporting = .*$/error_reporting = E_ERROR | E_WARNING | E_PARSE/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/session.gc_probability = .*$/session.gc_probability = 1/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/session.gc_divisor = .*$/session.gc_divisor = 100/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/allow_url_fopen = .*$/allow_url_fopen = Off/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/expose_php = .*$/expose_php = Off/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/^;\?max_input_nesting_level = .*$/max_input_nesting_level = 4/" /etc/php/8.4/cli/php.ini && \
    sed -i "s/^;\?session.upload_progress.enabled = .*$/session.upload_progress.enabled = Off/" /etc/php/8.4/cli/php.ini

# Capture the git commit for this build if we provide one
ARG GIT_COMMIT=prod

# Setup persistent environment variables
ENV CMS_DEV_MODE=false \
    OPENSSL_CONF=/etc/ssl/openssl-legacy.cnf \
    INSTALL_TYPE=docker \
    XMR_HOST=xmr \
    CMS_SERVER_NAME=localhost \
    MYSQL_HOST=mysql \
    MYSQL_USER=cms \
    MYSQL_PASSWORD=none \
    MYSQL_PORT=3306 \
    MYSQL_DATABASE=cms \
    MYSQL_BACKUP_ENABLED=true \
    MYSQL_ATTR_SSL_CA=none \
    MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=true \
    CMS_SMTP_SERVER=smtp.gmail.com:587 \
    CMS_SMTP_USERNAME=none \
    CMS_SMTP_PASSWORD=none \
    CMS_SMTP_USE_TLS=YES \
    CMS_SMTP_USE_STARTTLS=YES \
    CMS_SMTP_REWRITE_DOMAIN=gmail.com \
    CMS_SMTP_HOSTNAME=none \
    CMS_SMTP_FROM_LINE_OVERRIDE=YES \
    CMS_SMTP_FROM=none \
    CMS_ALIAS=none \
    CMS_PHP_SESSION_GC_MAXLIFETIME=1440 \
    CMS_PHP_POST_MAX_SIZE=2G \
    CMS_PHP_UPLOAD_MAX_FILESIZE=2G \
    CMS_PHP_MAX_EXECUTION_TIME=300 \
    CMS_PHP_MEMORY_LIMIT=256M \
    CMS_PHP_CLI_MAX_EXECUTION_TIME=0 \
    CMS_PHP_CLI_MEMORY_LIMIT=256M \
    CMS_PHP_COOKIE_SECURE=Off \
    CMS_PHP_COOKIE_HTTP_ONLY=On \
    CMS_PHP_COOKIE_SAMESITE=Lax \
    CMS_APACHE_START_SERVERS=2 \
    CMS_APACHE_MIN_SPARE_SERVERS=5 \
    CMS_APACHE_MAX_SPARE_SERVERS=10 \
    CMS_APACHE_MAX_REQUEST_WORKERS=60 \
    CMS_APACHE_MAX_CONNECTIONS_PER_CHILD=300 \
    CMS_APACHE_TIMEOUT=30 \
    CMS_APACHE_OPTIONS_INDEXES=false \
    CMS_QUICK_CHART_URL=http://cms-quickchart:3400 \
    CMS_APACHE_SERVER_TOKENS=OS \
    CMS_APACHE_LOG_REQUEST_TIME=false \
    CMS_USE_MEMCACHED=false \
    MEMCACHED_HOST=memcached \
    MEMCACHED_PORT=11211 \
    CMS_USAGE_REPORT=true \
    XTR_ENABLED=true \
    GIT_COMMIT=$GIT_COMMIT

# Expose port 80
EXPOSE 80

# Map the source files into /var/www/cms
RUN mkdir -p /var/www/cms

# Composer generated vendor files
COPY --from=composer /app /var/www/cms

# Copy dist built webpack app folder to web
COPY --from=webpack /app/web/dist /var/www/cms/web/dist

# Copy modules built webpack app folder to cms modules
COPY --from=webpack /app/modules /var/www/cms/modules

# Copy the built React app to the cms web asset folder (served under /app)
COPY --from=vite /app/frontend/dist /var/www/cms/web/app

# All other files (.dockerignore excludes many things, but we tidy up the rest below)
COPY --chown=www-data:www-data . /var/www/cms

# OpenOOH specification
RUN mkdir /var/www/cms/openooh \
    && curl -o /var/www/cms/openooh/specification.json https://raw.githubusercontent.com/openooh/venue-taxonomy/main/specification.json

# Help Links
RUN curl -o /var/www/cms/help-links.yaml https://raw.githubusercontent.com/xibosignage/xibo-manual/master/help-links.yaml || true

# Capability matrix, verified in the capability-matrix stage (empty when none was fetched)
COPY --from=capability-matrix /out/ /var/www/cms/capability-matrix/

# Git commit fallback
RUN echo $GIT_COMMIT > /var/www/cms/commit.sha

# CMS version (calendar version, e.g. 2026.09.01), passed in by release builds.
# Left unset for any other build, in which case no file is written and the CMS
# reports "dev" (Environment::getVersion(); the image has no .git to read a branch from).
ARG CMS_VERSION
RUN if [ -n "$CMS_VERSION" ]; then echo "$CMS_VERSION" > /var/www/cms/version; fi

# Tidy up
RUN rm /var/www/cms/composer.* && \
    rm -r /var/www/cms/docker && \
    rm -r /var/www/cms/tests && \
    rm /var/www/cms/.dockerignore && \
    rm /var/www/cms/phpunit.xml && \
    rm /var/www/cms/package.json && \
    rm /var/www/cms/package-lock.json && \
    rm -r /var/www/cms/ui && \
    rm -r /var/www/cms/frontend && \
    rm /var/www/cms/webpack.config.js

# Map a volumes to this folder.
# Our CMS files, library, cache and backups will be in here.
RUN mkdir -p /var/www/cms/library/temp &&  \
    mkdir -p /var/www/backup && \
    mkdir -p /var/www/cms/cache && \
    mkdir -p /var/www/cms/web/userscripts && \
    chown -R www-data:www-data /var/www/cms && \
    chmod +x /entrypoint.sh /usr/local/bin/httpd-foreground /usr/local/bin/wait-for-command.sh \
    /etc/periodic/15min/cms-db-backup && \
    mkdir -p /run/apache2 && \
    ln -sf /usr/bin/msmtp /usr/sbin/sendmail && \
    chmod 777 /tmp

# Expose volume mount points
VOLUME /var/www/cms/library
VOLUME /var/www/cms/custom
VOLUME /var/www/backup
VOLUME /var/www/cms/web/userscripts
VOLUME /var/www/cms/ca-certs

CMD ["/entrypoint.sh"]
