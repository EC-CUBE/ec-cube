ARG TAG=8.2-apache
FROM php:${TAG}

ENV APACHE_DOCUMENT_ROOT /var/www/html

RUN apt update \
  && apt upgrade -y \
  && apt install --no-install-recommends -y \
    apt-transport-https \
    apt-utils \
    build-essential \
    curl \
    debconf-utils \
    gcc \
    git \
    vim \
    gnupg2 \
    libfreetype6-dev \
    libicu-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libpq-dev \
    libzip-dev \
    locales \
    ssl-cert \
    unzip \
    zlib1g-dev \
    libwebp-dev \
    libonig-dev \
  && apt upgrade -y ca-certificates \
  && apt clean \
  && rm -rf /var/lib/apt/lists/* \
  && echo "en_US.UTF-8 UTF-8" >/etc/locale.gen \
  && locale-gen \
  ;

# PHP 8.5 以降は opcache がコアに静的組み込みされ共有モジュール (.so) を生成しないため、
# EXT_INSTALL_ARGS から opcache を外す。インストール対象はワークフロー側でバージョン別に制御する。
ARG GD_OPTIONS="--with-freetype --with-jpeg --with-webp"
ARG EXT_INSTALL_ARGS="zip gd mysqli pdo_mysql opcache intl"

RUN docker-php-ext-install -j$(nproc) pgsql pdo_pgsql \
  && docker-php-ext-configure gd ${GD_OPTIONS} \
  && docker-php-ext-install -j$(nproc) ${EXT_INSTALL_ARGS} \
  ;

# PHP 8.6 以降の公式イメージは pecl / pear と一緒に mbstring の組み込みもやめた (docker-library/php#1654)。
# 8.5 以前のイメージには組み込み済みのため、読み込まれていない場合だけビルドする。
RUN php -r 'exit(extension_loaded("mbstring") ? 0 : 1);' \
  || docker-php-ext-install -j$(nproc) mbstring \
  ;

# PHP 8.6 以降の公式イメージは pecl / pear を同梱しない (docker-library/php#1654)。
# 公式ドキュメントの "Other extensions" の手順 (取得 → sha256 検証 → phpize) で全バージョン共通にビルドする。
# PHP 8.6 でビルドできるのは APCu 5.2.0 以降。
ARG APCU_VERSION=5.2.0
ARG APCU_SHA256=3ee4330c8405c30f2befa8af0824d634cd8a08abf0393f999a56d2e44069281b
RUN curl -fsSL "https://pecl.php.net/get/apcu-${APCU_VERSION}.tgz" -o /tmp/apcu.tgz \
  && echo "${APCU_SHA256}  /tmp/apcu.tgz" | sha256sum -c - \
  && mkdir -p /tmp/apcu \
  && tar -xzf /tmp/apcu.tgz -C /tmp/apcu --strip-components=1 "apcu-${APCU_VERSION}" \
  && ( cd /tmp/apcu && phpize && ./configure && make -j"$(nproc)" && make install ) \
  && rm -rf /tmp/apcu /tmp/apcu.tgz \
  && docker-php-ext-enable apcu \
  ;

RUN mkdir -p ${APACHE_DOCUMENT_ROOT} \
  && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
  && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
  ;

RUN a2enmod rewrite headers ssl
# Enable SSL
RUN ln -s /etc/apache2/sites-available/default-ssl.conf /etc/apache2/sites-enabled/default-ssl.conf
# see https://stackoverflow.com/questions/73294020/docker-couldnt-create-the-mpm-accept-mutex/73303983#73303983
RUN echo "Mutex posixsem" >> /etc/apache2/apache2.conf
EXPOSE 443

# Use the default production configuration
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
# Override with custom configuration settings
COPY dockerbuild/php.ini $PHP_INI_DIR/conf.d/
COPY dockerbuild/docker-php-entrypoint /usr/local/bin/

RUN curl -sS https://getcomposer.org/installer \
  | php \
  && mv composer.phar /usr/bin/composer

RUN composer config -g repos.packagist composer https://packagist.jp

COPY . ${APACHE_DOCUMENT_ROOT}
WORKDIR ${APACHE_DOCUMENT_ROOT}

RUN find ${APACHE_DOCUMENT_ROOT} \( -path ${APACHE_DOCUMENT_ROOT}/vendor -prune \) -or -print0 \
  | xargs -0 chown www-data:www-data \
  && find ${APACHE_DOCUMENT_ROOT} \( -path ${APACHE_DOCUMENT_ROOT}/vendor -prune \) -or \( -type d -print0 \) \
  | xargs -0 chmod g+s \
  ;

HEALTHCHECK --interval=10s --timeout=5s --retries=30 CMD pgrep apache
