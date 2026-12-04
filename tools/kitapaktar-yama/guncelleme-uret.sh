#!/usr/bin/env bash
# downloads/kitapaktar-<sürüm>-guncelleme.zip dosyasını üretir:
#   app/kitapaktar.jar  (jar-uret.sh ile 1.4.2 jar'ından)
#   app/kitapaktar.cfg, OKU-KURULUM.txt, kitapaktar-chromium.bat  (paket/ klasöründen)
# Bu zip hem sunucudaki filigran temizleyicisinin (Dockerfile ilk aşama) hem de tam paketin
# (paketle.sh, Dockerfile app-bundle aşaması) kaynağıdır.
#
# Kullanım: guncelleme-uret.sh <1.4.2 dağıtımının app/ klasörü> <çıktı zip'i>
#   ör.   guncelleme-uret.sh kitapekapp-1.4.2/app downloads/kitapaktar-1.5.0-guncelleme.zip
set -euo pipefail

YAMA=$(cd "$(dirname "$0")" && pwd)
APP=$1
OUT=$2
case "$OUT" in /*) ;; *) OUT="$PWD/$OUT" ;; esac
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

mkdir -p "$WORK/z/app"
bash "$YAMA/jar-uret.sh" "$APP" "$WORK/z/app/kitapaktar.jar" "$WORK/jar"
cp "$YAMA/paket/kitapaktar.cfg" "$WORK/z/app/kitapaktar.cfg"
cp "$YAMA/paket/OKU-KURULUM.txt" "$YAMA/paket/kitapaktar-chromium.bat" "$WORK/z/"

# Jar ile cfg aynı sürümü söylemeli
JV=$(unzip -p "$WORK/z/app/kitapaktar.jar" application.properties | sed -n 's/^app\.version=//p' | tr -d '\r')
grep -qx -- "java-options=-Dapp.version=$JV" "$WORK/z/app/kitapaktar.cfg" \
  || { echo "HATA: jar sürümü ($JV) ile paket/kitapaktar.cfg uyuşmuyor" >&2; exit 1; }

mkdir -p "$(dirname "$OUT")"
rm -f "$OUT"
(cd "$WORK/z" && find . -exec touch -d '2026-01-01 00:00:00' {} + && zip -qX -9 -r "$OUT" app OKU-KURULUM.txt kitapaktar-chromium.bat)
unzip -l "$OUT"
