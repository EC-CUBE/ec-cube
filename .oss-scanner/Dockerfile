# Anthropic OSS Scanner 用のビルド環境（4.0）。
# スキャナはこの Dockerfile をネットワークありでビルドし、以降はネットワークなしで解析する。
# テストに必要なもの（dev 依存・PHPUnit・DB スキーマ・フィクスチャ）はすべてここで用意する。
# DB は単一コンテナで完結させるため SQLite を使う（Travis の sqlite3 構成と同じ）。
FROM php:7.3-cli-buster

ENV DEBIAN_FRONTEND=noninteractive

# Debian 10 (buster) は deb.debian.org から外れたため、アーカイブへ向け直す。
# スキャナが足す Claude Code は Debian 10 以上が対象のため、stretch (Debian 9) は使わない
RUN printf 'deb http://archive.debian.org/debian buster main\ndeb http://archive.debian.org/debian-security buster/updates main\n' > /etc/apt/sources.list \
  && rm -f /etc/apt/sources.list.d/* \
  && echo 'Acquire::Check-Valid-Until "false";' > /etc/apt/apt.conf.d/99archive

RUN apt-get update \
  && apt-get install -y --no-install-recommends \
    ca-certificates curl git unzip \
    libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libpq-dev libzip-dev libwebp-dev zlib1g-dev \
  && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype-dir=/usr --with-jpeg-dir=/usr --with-webp-dir=/usr \
  && docker-php-ext-install -j"$(nproc)" pgsql pdo_pgsql zip gd mysqli pdo_mysql opcache intl \
  && pecl install apcu-5.1.21 && echo "extension=apcu.so" > /usr/local/etc/php/conf.d/apc.ini

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
  && echo "memory_limit=-1" > "$PHP_INI_DIR/conf.d/zz-memory.ini" \
  && echo "apc.enable_cli=1" >> "$PHP_INI_DIR/conf.d/zz-memory.ini"

# 4.0 の composer.lock は Composer 1 系のプラグインを含む。Composer 2.2 で、プラグインを動かさずに入れる
COPY --from=composer:2.2 /usr/bin/composer /usr/bin/composer

# scanner contract: the checkout lives inside the image, at /src
COPY . /src
WORKDIR /src

ENV APP_ENV=test \
    DATABASE_URL=sqlite:///var/eccube.db \
    DATABASE_SERVER_VERSION=3 \
    MAILER_URL=null://localhost

# dev 依存（PHPUnit など）を含めて入れる
RUN composer install --no-interaction --no-scripts --no-plugins --ignore-platform-req=composer-plugin-api \
  && composer dumpautoload -o --no-plugins

# bin/phpunit（simple-phpunit）は初回に PHPUnit をダウンロードする。ネットワークなしの解析に備えてここで取得する
RUN bin/phpunit --version

# .env が無いと、本番環境（APP_ENV=prod）の起動時にインストーラーへ転送される
# php.ini-production は variables_order に E を含まないため、起動時に渡した APP_ENV が $_SERVER に載らず、
# index.php は .env を読む。.env.dist のままだと dev・デバッグ有効（/_profiler/ が開く）で動くため、本番の値にする
RUN cp -p .env.dist .env \
  && sed -i -e 's/^APP_ENV=.*/APP_ENV=prod/' -e 's/^APP_DEBUG=.*/APP_DEBUG=0/' .env \
  && grep -E '^APP_(ENV|DEBUG)=' .env

# SQLite は CREATE DATABASE が無いため schema:create だけで DB ファイルが作られる
RUN bin/console doctrine:schema:create \
  && bin/console eccube:fixtures:load

# 動作確認（1 ファイル）。失敗してもビルドは止めない（スキャナの手引きどおり）。全体の実行コマンドは threat_model.md にある
RUN (bin/phpunit tests/Eccube/Tests/Service/TaxRuleServiceTest.php \
     || echo "WARNING: phpunit reported failures")
