#!/usr/bin/env bash
# PHP 8.5 (production's version) with gd, in ~/.cs-php: for ./scripts/check.sh on a
# Linux x86-64 machine with an older PHP. No root, nothing outside that folder; delete it to undo. It uses
# conda-forge packages and php-src from GitHub, the hosts a Claude workspace can reach.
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
