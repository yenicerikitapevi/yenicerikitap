#!/usr/bin/env bash
# kitapaktar jar'ını 1.4.2 dağıtımındaki jar'dan sıfırdan üretir (README "Yeniden üretme" adımlarının aynısı).
#
# Kullanım: jar-uret.sh <1.4.2 dağıtımının app/ klasörü> <çıktı jar'ı> [çalışma klasörü]
#   ör.   jar-uret.sh kitapekapp-1.4.2/app /tmp/kitapaktar.jar
# Gerekenler: JDK 17 ya da sonrası (javac, java, jar), unzip.
set -euo pipefail

SURUM=1.5.0
AD=kitapaktar

APP=$(cd "$1" && pwd)
OUT=$2
YAMA=$(cd "$(dirname "$0")" && pwd)
WORK=${3:-$(mktemp -d)}
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)

TABAN_JAR="$APP/kit-app-1.4.2-small.jar"
BB="$APP/deps/byte-buddy-1.14.12.jar"   # yalnızca yama aracının ASM'si için (pakete girmez)
for f in "$TABAN_JAR" "$BB"; do
  [ -f "$f" ] || { echo "HATA: $f yok (1.4.2 dağıtımının app/ klasörü verilmeli)" >&2; exit 1; }
done

cd "$WORK"
rm -rf cls out
mkdir cls out
(cd cls && unzip -q "$TABAN_JAR")

# 1) Derlenmiş sınıflara ASM yaması
javac -encoding UTF-8 -cp "$BB" -d out "$YAMA/Patch.java"
java -cp "$BB:out" Patch cls

# 2) Eklenen sınıflar
javac -encoding UTF-8 --release 17 -cp "cls:$APP/deps/*" -d cls \
  "$YAMA/com/netarti/nkapp/ui/LimitText.java" "$YAMA/com/netarti/nkapp/ui/SoldCheck.java" "$YAMA/com/netarti/nkapp/ui/SidePanels.java" \
  "$YAMA/com/netarti/nkapp/utility/WmAlign.java" "$YAMA/com/netarti/nkapp/utility/WmLogo.java" \
  "$YAMA/com/netarti/nkapp/utility/WmTile.java"

# 3) Kaynak dosyalar: ad ve sürüm; günlük dosyası adı
sed -i -e "s/^app\.version=.*/app.version=$SURUM/" -e "s/^app\.name=.*/app.name=$AD/" cls/application.properties
grep -qx "app.version=$SURUM" cls/application.properties && grep -qx "app.name=$AD" cls/application.properties \
  || { echo "HATA: application.properties düzenlenemedi" >&2; exit 1; }
sed -i -e "s#\${user.home}/kitApp/logs#\${user.home}/$AD/logs#" \
       -e "s#/kitapp\.log<#/$AD.log<#" -e "s#/kitapp-%d#/$AD-%d#" cls/logback.xml
grep -q "/$AD.log<" cls/logback.xml || { echo "HATA: logback.xml düzenlenemedi" >&2; exit 1; }

# 4) Paketleme: 1.4.2'nin kendi MANIFEST.MF dosyasıyla
cp cls/META-INF/MANIFEST.MF MANIFEST.MF
rm cls/META-INF/MANIFEST.MF
rmdir cls/META-INF 2>/dev/null || true
mkdir -p "$(dirname "$OUT")"
rm -f "$OUT"
jar cfm "$OUT" MANIFEST.MF -C cls .
echo "Üretildi: $OUT ($(wc -c < "$OUT") bayt)"
