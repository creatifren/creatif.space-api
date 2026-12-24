#!/usr/bin/env bash
# PHP 8.5 (production's version) with gd, in ~/.cs-php: for ./scripts/check.sh on a
# Linux x86-64 machine with an older PHP. No root, nothing outside that folder; delete it to undo. It uses
# conda-forge packages and php-src from GitHub, the hosts a Claude workspace can reach.
#   ./scripts/setup-php.sh         PHP for PHPStan, Pest and the contract smoke (about a minute)
#   ./scripts/setup-php.sh mysql   the same, plus MySQL 8.0 and a PHP that talks to it, for scripts/pest-mysql.sh
#                                  (about 4 minutes in all). conda's PHP has no MySQL driver, and one added to it cannot
#                                  log in, so this PHP is compiled whole, with the driver built in (mysqlnd, as in production).
set -euo pipefail
H="${CS_PHP_HOME:-$HOME/.cs-php}"; mkdir -p "$H"; cd "$H"
CF=https://conda.anaconda.org/conda-forge
export MAMBA_ROOT_PREFIX="$H/root" MAMBA_SSL_VERIFY="${SSL_CERT_FILE:-<system>}"
if [[ ! -x bin/micromamba ]]; then
  read -r F SUM < <(curl -fsSL $CF/linux-64/current_repodata.json | python3 -c 'import json,sys; p=json.load(sys.stdin)["packages"]; k=max((v["timestamp"],k) for k,v in p.items() if v["name"]=="micromamba")[1]; print(k,p[k]["sha256"])')
  curl -fsSL "$CF/linux-64/$F" -o mm.tar.bz2; echo "$SUM  mm.tar.bz2" | sha256sum -c --quiet
  tar xjf mm.tar.bz2 bin/micromamba; rm mm.tar.bz2
fi
bin/micromamba create -y -q -p "$H/env" -c conda-forge --override-channels "php=8.5" \
  libgd libpng libjpeg-turbo libwebp freetype zlib pkg-config autoconf c-compiler make
E="$H/env"; export PATH="$E/bin:$PATH" PKG_CONFIG_PATH="$E/lib/pkgconfig" CONDA_PREFIX="$E"
V="$(php -r 'echo PHP_VERSION;')"; S="$H/php-src-php-$V"
if [[ ! -d "$S" ]]; then # unpacked aside first: a download cut short leaves nothing that looks ready
  rm -rf tmp; mkdir tmp; curl -fsSL "https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-$V" | tar xz -C tmp; mv tmp/* .; rmdir tmp
fi
ext() { # name configure-flags...
  ( set +e; cd "$S/ext/$1" || exit 1; make distclean >/dev/null 2>&1; phpize && ./configure --with-php-config="$E/bin/php-config" "${@:2}" && make -j"$(nproc)" && make install
  ) > "$H/$1.log" 2>&1 || { tail -20 "$H/$1.log"; echo "building $1 failed"; exit 1; }
}
ext gd --with-jpeg --with-webp --with-freetype
printf 'extension=gd\nmemory_limit=2G\n' > "$E/lib/php.ini"
php -r 'foreach (["gd","intl","bcmath","zip"] as $x) if (!extension_loaded($x)) { echo "missing $x\n"; exit(1); } echo "PHP ".PHP_VERSION." ready\n";'

[[ "${1:-}" == mysql ]] || exit 0
[[ -x "$H/mysql/bin/mysqld" ]] || bin/micromamba create -y -q -p "$H/mysql" -c conda-forge --override-channels "mysql-server=8.0" "mysql-client=8.0"
bin/micromamba create -y -q -p "$H/dev" -c conda-forge --override-channels c-compiler cxx-compiler make autoconf bison re2c pkg-config \
  libxml2-devel libcurl openssl icu oniguruma sqlite zlib libzip libsodium libiconv libpng libjpeg-turbo libwebp freetype
if [[ "$("$H/php-mysql/bin/php" -r 'echo PHP_VERSION;' 2>/dev/null)" != "$V" ]]; then
  D="$H/dev"; rm -rf "$H/build" "$H/php-mysql"; mkdir "$H/build"
  curl -fsSL "https://codeload.github.com/php/php-src/tar.gz/refs/tags/php-$V" | tar xz -C "$H/build" --strip-components=1
  ( set -e; cd "$H/build"
    export PATH="$D/bin:$PATH" PKG_CONFIG_PATH="$D/lib/pkgconfig" CONDA_PREFIX="$D"
    export CC=x86_64-conda-linux-gnu-gcc CXX=x86_64-conda-linux-gnu-g++ CFLAGS=-O1 CXXFLAGS=-O1 CPPFLAGS="-I$D/include" LDFLAGS="-L$D/lib -Wl,-rpath,$D/lib"
    ./buildconf --force
    ./configure --prefix="$H/php-mysql" --disable-cgi --disable-phpdbg --without-pear --with-pdo-mysql=mysqlnd --with-iconv="$D" \
      --enable-bcmath --enable-pcntl --enable-intl --enable-mbstring --enable-exif --enable-sockets --with-curl --with-openssl \
      --with-zlib --with-zip --with-sodium --enable-gd --with-jpeg --with-webp --with-freetype
    make -j"$(nproc)"; make install
  ) > "$H/php-mysql.log" 2>&1 & b=$!; trap 'pkill -P $b 2>/dev/null; kill $b 2>/dev/null; exit 130' INT TERM; wait $b || { tail -20 "$H/php-mysql.log" | cut -c1-300; echo "building PHP with MySQL failed"; exit 1; }
  trap - INT TERM; rm -rf "$H/build"
fi
"$H/php-mysql/bin/php" -r 'if (!extension_loaded("pdo_mysql")) { echo "missing pdo_mysql\n"; exit(1); } echo "PHP ".PHP_VERSION." with MySQL ready\n";'
