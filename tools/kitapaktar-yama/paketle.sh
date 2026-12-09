#!/usr/bin/env bash
# kitapaktar tam paketi: GitHub'daki 1.4.2 dağıtım zip'inden küçültülmüş, yeniden adlandırılmış paket üretir.
#
# Kullanım: paketle.sh <1.4.2 dağıtım zip'i> <kitapaktar-<sürüm>-guncelleme.zip> <çıktı klasörü> [çalışma klasörü]
# Çıktı:    <çıktı klasörü>/kitapaktar-guncel.zip  (içinde kitapaktar-<sürüm>/ klasörü)
#           <çıktı klasörü>/kitapaktar-guncel.txt  (yalnızca sürüm, ör. 1.5.0)
#
# Dockerfile'ın app-bundle aşaması bunu çağırır; yerelde de aynı şekilde çalışır (bash, unzip, zip yeterli).
#
# Yöntem ("güvenli küçültme"): Java çalışma ortamı (runtime/lib/modules) YENİDEN KURULMAZ; yalnızca aşağıdaki
# listelerde adı geçen, çalışma anında kullanılmadığı kanıtlanmış dosyalar silinir. Listedeki bir dosya tabanda
# yoksa ya da tabanda beklenmeyen bir şey varsa betik açık bir hata mesajıyla durur (paket üretilmez; site bu
# durumda eski indirme düzenine döner). Silmeden sonra "beklenen dosyalar" ve cfg/classpath tutarlılığı denetlenir.
set -euo pipefail

hata() { echo "HATA (paketle.sh): $*" >&2; exit 1; }

[ $# -ge 3 ] || hata "kullanım: paketle.sh <1.4.2 zip> <güncelleme zip> <çıktı klasörü> [çalışma klasörü]"
TABAN=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
GUNC=$(cd "$(dirname "$2")" && pwd)/$(basename "$2")
mkdir -p "$3"; CIKTI=$(cd "$3" && pwd)
WORK=${4:-$(mktemp -d)}
[ -f "$TABAN" ] || hata "taban zip yok: $TABAN"
[ -f "$GUNC" ] || hata "güncelleme zip yok: $GUNC"

SURUM=$(basename "$GUNC" | sed -n 's/^kitapaktar-\(.*\)-guncelleme\.zip$/\1/p')
[ -n "$SURUM" ] || hata "güncelleme zip adı kitapaktar-<sürüm>-guncelleme.zip olmalı: $(basename "$GUNC")"
AD=kitapaktar
KLASOR="$AD-$SURUM"

# ---------------------------------------------------------------------------------------------
# SİLİNECEKLER (yollar paket köküne göre; her biri tabanda bulunmak ZORUNDA)
# ---------------------------------------------------------------------------------------------

# Eski adlar ve kopyalar: kit-app.exe, kitapekapp.exe'nin bayt bayt aynısı (kitapekapp.exe kitapaktar.exe olur).
# Bat dosyalarına gerek yok: jar'daki app.browser=chrome varsayılan, Chrome yolu kendiliğinden aranıyor
# (PlaywrightOperations: App Paths → where chrome → bilinen yollar). Chrome'u olmayanlar için tek bir
# kitapaktar-chromium.bat güncelleme zip'inden gelir.
# app/.jpackage.xml başlatıcı tarafından okunmaz (exe'de ".jpackage.xml" dizesi yok); cfg exe adıyla bulunur.
SIL_KOK=(
  kit-app.exe
  kit-app-chrome.bat
  kit-app-playwright.bat
  kitapekapp-chrome.bat
  kitapekapp-playwright.bat
  app/.jpackage.xml
  app/kit-app.cfg
  app/kitapekapp.cfg
  app/kit-app-1.4.2-small.jar
)

# app/deps: çalışma anında kullanılmayan jar'lar.
# - Test kütüphaneleri (junit, mockito, assertj, mockwebserver, hamcrest, opentest4j, apiguardian, objenesis,
#   byte-buddy): uygulama ve kalan jar'lar bunlara başvurmaz; tek istisna playwright'ın JUnit eklentisi
#   (com.microsoft.playwright.junit / impl.junit) ve doğrulama sınıfları (assertions, AssertionsBase); uygulama
#   bunları hiç kullanmaz (yalnızca Playwright, Browser, BrowserContext, BrowserType, Page, Locator, Response, Cookie).
# - Yalnızca derleme zamanı açıklamaları: annotations-13.0 (org.jetbrains), error_prone_annotations.
# - Sınıfsız kabuk jar'lar: okhttp-5.3.2.jar, okio-3.16.4.jar (yalnızca Kotlin metadata; sınıflar -jvm jar'larında).
# - javafx-*.jar: son eksizler boş (sınıfsız); -win jar'ları runtime içindeki JavaFX modülleri tarafından gölgelenir
#   (sistem imajındaki modüller önce çözülür; DLL'ler runtime/bin/javafx'ten yüklenir, 17.0.17 imzası tutuyor).
SIL_DEPS=(
  annotations-13.0.jar
  apiguardian-api-1.1.2.jar
  assertj-core-3.25.3.jar
  byte-buddy-1.14.12.jar
  byte-buddy-agent-1.14.12.jar
  error_prone_annotations-2.41.0.jar
  hamcrest-core-1.3.jar
  javafx-base-17.0.9-win.jar
  javafx-base-17.0.9.jar
  javafx-controls-17.0.9-win.jar
  javafx-controls-17.0.9.jar
  javafx-graphics-17.0.9-win.jar
  javafx-graphics-17.0.9.jar
  javafx-media-17.0.9-win.jar
  javafx-media-17.0.9.jar
  javafx-swing-17.0.9-win.jar
  javafx-swing-17.0.9.jar
  javafx-web-17.0.9-win.jar
  javafx-web-17.0.9.jar
  junit-4.13.2.jar
  junit-jupiter-5.10.2.jar
  junit-jupiter-api-5.10.2.jar
  junit-jupiter-engine-5.10.2.jar
  junit-jupiter-params-5.10.2.jar
  junit-platform-commons-1.10.2.jar
  junit-platform-engine-1.10.2.jar
  mockito-core-5.11.0.jar
  mockito-junit-jupiter-5.11.0.jar
  mockwebserver-5.3.2.jar
  mockwebserver3-5.3.2.jar
  objenesis-3.3.jar
  okhttp-5.3.2.jar
  okio-3.16.4.jar
  opentest4j-1.3.0.jar
)

# runtime: Java çalışma ortamı. lib/modules, conf/, lib/security, tzmappings, jvm.cfg, legal/ ve
# javafx/web/media dışındaki tüm DLL'ler KALIR.
# - WebView ve Media DLL'leri: uygulama javafx.scene.web / javafx.scene.media kullanmaz (95 MB'ın 94,9'u jfxwebkit).
# - JDK geliştirici araçları (javac, jar, jlink, jpackage, ...): uygulama çalıştırmaz. java.exe (playwright modu
#   Chromium kurulumu için alt süreç açar) ve javaw.exe KALIR.
# - lib/ct.sym (yalnızca javac --release için), lib/jvm.lib ve lib/jawt.lib (C bağlama kitaplıkları).
SIL_RUNTIME=(
  bin/javafx/jfxwebkit.dll
  bin/javafx/jfxmedia.dll
  bin/javafx/fxplugins.dll
  bin/javafx/gstreamer-lite.dll
  bin/javafx/glib-lite.dll
  bin/jabswitch.exe
  bin/jaccessinspector.exe
  bin/jaccesswalker.exe
  bin/jar.exe
  bin/jarsigner.exe
  bin/javac.exe
  bin/javadoc.exe
  bin/javap.exe
  bin/jcmd.exe
  bin/jconsole.exe
  bin/jdb.exe
  bin/jdeprscan.exe
  bin/jdeps.exe
  bin/jfr.exe
  bin/jhsdb.exe
  bin/jimage.exe
  bin/jinfo.exe
  bin/jlink.exe
  bin/jmap.exe
  bin/jmod.exe
  bin/jpackage.exe
  bin/jps.exe
  bin/jrunscript.exe
  bin/jshell.exe
  bin/jstack.exe
  bin/jstat.exe
  bin/jstatd.exe
  bin/keytool.exe
  bin/kinit.exe
  bin/klist.exe
  bin/ktab.exe
  bin/rmiregistry.exe
  bin/serialver.exe
  lib/ct.sym
  lib/jvm.lib
  lib/jawt.lib
)

# Güncelleme zip'inde olması gerekenler (başka bir şey olmamalı)
GUNC_ICERIK=(app/kitapaktar.jar app/kitapaktar.cfg OKU-KURULUM.txt kitapaktar-chromium.bat)

# Pakette MUTLAKA bulunması gerekenler (silmeden sonra denetlenir)
BEKLENEN=(
  "$AD.exe" "$AD-chromium.bat" OKU-KURULUM.txt
  "app/$AD.cfg" "app/$AD.jar"
  runtime/release
  runtime/bin/java.exe runtime/bin/javaw.exe runtime/bin/server/jvm.dll runtime/bin/jli.dll
  runtime/bin/java.dll runtime/bin/awt.dll runtime/bin/net.dll runtime/bin/nio.dll runtime/bin/zip.dll
  runtime/bin/prefs.dll runtime/bin/jimage.dll runtime/bin/verify.dll runtime/bin/fontmanager.dll
  runtime/bin/javajpeg.dll runtime/bin/vcruntime140.dll runtime/bin/msvcp140.dll runtime/bin/ucrtbase.dll
  runtime/bin/api-ms-win-core-console-l1-1-0.dll
  runtime/bin/javaaccessbridge.dll runtime/bin/windowsaccessbridge-64.dll
  runtime/bin/javafx/glass.dll runtime/bin/javafx/prism_d3d.dll runtime/bin/javafx/prism_sw.dll
  runtime/bin/javafx/prism_common.dll runtime/bin/javafx/decora_sse.dll runtime/bin/javafx/javafx_font.dll
  runtime/bin/javafx/javafx_iio.dll runtime/bin/javafx/vcruntime140.dll runtime/bin/javafx/msvcp140.dll
  runtime/lib/modules runtime/lib/tzmappings runtime/lib/tzdb.dat runtime/lib/jvm.cfg
  runtime/lib/javafx.properties runtime/lib/security/cacerts runtime/lib/fontconfig.bfc
  runtime/conf/security/java.security runtime/conf/net.properties
)
# Kökte ve app/ altında yalnızca bunlar olabilir
KOK_IZINLI="OKU-KURULUM.txt app $AD-chromium.bat $AD.exe runtime"
APP_IZINLI="$AD.cfg $AD.jar deps"

# ---------------------------------------------------------------------------------------------

echo "== kitapaktar $SURUM paketi: taban $(basename "$TABAN"), güncelleme $(basename "$GUNC")"
rm -rf "$WORK/b" "$WORK/$KLASOR"
mkdir -p "$WORK/b"
unzip -q "$TABAN" -d "$WORK/b"

# Tabandaki tek klasör (GitHub'daki 1.4.2 zip'inde kitapekapp-1.4.2/)
set -- "$WORK"/b/kitapekapp-*
[ $# -eq 1 ] && [ -d "$1" ] || hata "taban zip'inde tek bir kitapekapp-* klasörü bekleniyordu"
mv "$1" "$WORK/$KLASOR"
P="$WORK/$KLASOR"
cd "$P"

[ -f kitapekapp.exe ] || hata "tabanda kitapekapp.exe yok"
cmp -s kitapekapp.exe kit-app.exe || hata "kitapekapp.exe ile kit-app.exe aynı değil (beklenmedik taban)"

sil() {   # $1: önek, kalanlar: yollar
  local on=$1; shift
  for f in "$@"; do
    [ -f "$on$f" ] || hata "silinecekler listesindeki dosya tabanda yok: $on$f (taban beklenenden farklı)"
    rm -f "$on$f"
  done
  echo "   silindi: $# dosya ($on)"
}
echo "-- silme"
sil "" "${SIL_KOK[@]}"
sil app/deps/ "${SIL_DEPS[@]}"
sil runtime/ "${SIL_RUNTIME[@]}"
mv kitapekapp.exe "$AD.exe"

# --- jar küçültme: playwright driver-bundle (yalnızca Windows sürücüsü) ve jna (yalnızca Windows 64 bit yerel kitaplık)
jar_sinif_sayisi() { local l; l=$(unzip -Z1 "$1"); grep -c '\.class$' <<<"$l" || true; }

DB=app/deps/driver-bundle-1.57.0.jar
[ -f "$DB" ] || hata "$DB yok"
DB_SINIF=$(jar_sinif_sayisi "$DB")
PLATFORMLAR=$(unzip -Z1 "$DB" | sed -n 's#^driver/\([^/]*\)/.*#\1#p' | sort -u | tr '\n' ' ')
[ "$PLATFORMLAR" = "linux linux-arm64 mac mac-arm64 win32_x64 " ] \
  || hata "driver-bundle platformları beklenenden farklı: $PLATFORMLAR"
# DriverJar.platformDir() Windows'ta her zaman win32_x64 döndürür; yalnızca driver/win32_x64 okunur.
zip -q -d "$DB" 'driver/linux/*' 'driver/linux-arm64/*' 'driver/mac/*' 'driver/mac-arm64/*'
DB_LISTE=$(unzip -Z1 "$DB")
grep '^driver/' <<<"$DB_LISTE" | grep -v '^driver/$' | grep -v '^driver/win32_x64/' >/dev/null && hata "driver-bundle'da Windows dışı sürücü kaldı"
[ "$(jar_sinif_sayisi "$DB")" = "$DB_SINIF" ] || hata "driver-bundle sınıf sayısı değişti"
for e in com/microsoft/playwright/impl/driver/jar/DriverJar.class driver/win32_x64/node.exe driver/win32_x64/package/cli.js; do
  grep -x "$e" <<<"$DB_LISTE" >/dev/null || hata "driver-bundle'da $e yok"
done
echo "   driver-bundle: yalnızca driver/win32_x64 ($(wc -c < "$DB") bayt)"

JNA=app/deps/jna-5.13.0.jar
[ -f "$JNA" ] || hata "$JNA yok"
JNA_SINIF=$(jar_sinif_sayisi "$JNA")
JNA_SIL=$(unzip -Z1 "$JNA" | grep -E '^com/sun/jna/[^/]+/(lib)?jnidispatch\.[a-z]+$' | grep -v '^com/sun/jna/win32-x86-64/' || true)
[ -n "$JNA_SIL" ] || hata "jna'da yerel kitaplık bulunamadı (beklenmedik jar)"
JNA_DIR=$(printf '%s\n' $JNA_SIL | sed 's#[^/]*$##' | sort -u)
# shellcheck disable=SC2086
zip -q -d "$JNA" $JNA_SIL $JNA_DIR
JNA_LISTE=$(unzip -Z1 "$JNA")
grep -x 'com/sun/jna/win32-x86-64/jnidispatch.dll' <<<"$JNA_LISTE" >/dev/null || hata "jna'da win32-x86-64/jnidispatch.dll yok"
[ "$(grep -cE 'jnidispatch\.[a-z]+$' <<<"$JNA_LISTE")" = 1 ] || hata "jna'da birden çok yerel kitaplık kaldı"
[ "$(jar_sinif_sayisi "$JNA")" = "$JNA_SINIF" ] || hata "jna sınıf sayısı değişti"
echo "   jna: yalnızca win32-x86-64 ($(printf '%s\n' $JNA_SIL | wc -l) yerel kitaplık silindi)"

# --- güncelleme zip'i: jar, cfg, OKU-KURULUM.txt, kitapaktar-chromium.bat
GUNC_LISTE=$(unzip -Z1 "$GUNC" | grep -v '/$' | sort | tr '\n' ' ')
BEKLENEN_GUNC=$(printf '%s\n' "${GUNC_ICERIK[@]}" | sort | tr '\n' ' ')
[ "$GUNC_LISTE" = "$BEKLENEN_GUNC" ] || hata "güncelleme zip içeriği beklenenden farklı: $GUNC_LISTE"
unzip -q -o "$GUNC" -d "$P"

# ---------------------------------------------------------------------------------------------
echo "-- denetim"
for f in "${BEKLENEN[@]}"; do [ -f "$f" ] || hata "pakette beklenen dosya yok: $f"; done
[ "$(ls -A . | sort | tr '\n' ' ')" = "$(printf '%s\n' $KOK_IZINLI | sort | tr '\n' ' ')" ] \
  || hata "kök klasör beklenenden farklı: $(ls -A . | tr '\n' ' ')"
[ "$(ls -A app | sort | tr '\n' ' ')" = "$(printf '%s\n' $APP_IZINLI | sort | tr '\n' ' ')" ] \
  || hata "app/ klasörü beklenenden farklı: $(ls -A app | tr '\n' ' ')"
EXE=$(cd runtime/bin && ls *.exe | sort | tr '\n' ' ')
[ "$EXE" = "java.exe javaw.exe " ] || hata "runtime/bin'de beklenmeyen exe: $EXE"
JFX=$(ls runtime/bin/javafx)
grep -iE 'webkit|media|gstreamer|glib|fxplugins' <<<"$JFX" >/dev/null && hata "runtime/bin/javafx'te WebView/Media DLL'i kaldı"

# cfg: her classpath girdisi pakette var, her deps jar'ı classpath'te, ad ve sürüm doğru
CFG="app/$AD.cfg"
CFG_TXT=$(tr -d '\r' < "$CFG")
grep -x "app.mainclass=com.netarti.nkapp.AppLauncher" <<<"$CFG_TXT" >/dev/null || hata "cfg'de ana sınıf yok"
for o in "-Dapp.name=$AD" "-Dapp.version=$SURUM" "-Djpackage.app-version=$SURUM"; do
  grep -x -- "java-options=$o" <<<"$CFG_TXT" >/dev/null || hata "cfg'de java-options=$o yok"
done
# Sunucu adresi: yeni alan adı (kitaplarinefendisi.com). Bu adresle üretilmemiş eski güncelleme zip'leri eski alan adını
# taşır; eski adreste /api/ hiç yönlendirilmediği için o paketler de çalışır (yalnızca uyarı verilir, paket yine üretilir).
BASE_YENI="-Dbase.url=https://kitaplarinefendisi.com/api/nkapp"
BASE_ESKI="-Dbase.url=https://yenicerikitabevi.com/api/nkapp"
if ! grep -x -- "java-options=$BASE_YENI" <<<"$CFG_TXT" >/dev/null; then
  grep -x -- "java-options=$BASE_ESKI" <<<"$CFG_TXT" >/dev/null || hata "cfg'de java-options=$BASE_YENI yok"
  echo "UYARI: güncelleme zip'indeki cfg eski sunucu adresini kullanıyor ($BASE_ESKI); yeni adres için zip'i guncelleme-uret.sh ile yeniden üretin" >&2
fi
CP=$(sed -n 's#^app\.classpath=\$APPDIR\\##p' <<<"$CFG_TXT" | tr '\\' '/' | sort)
[ -n "$CP" ] || hata "cfg'de classpath yok"
grep '^app\.classpath=' <<<"$CFG_TXT" | grep -v '^app\.classpath=\$APPDIR\\' >/dev/null && hata "cfg'de \$APPDIR dışında classpath girdisi var"
for c in $CP; do [ -f "app/$c" ] || hata "cfg classpath girdisi pakette yok: app/$c"; done
DEPS=$(cd app && ls deps/*.jar | sort)
for d in $DEPS; do grep -x "$d" <<<"$CP" >/dev/null || hata "app/$d classpath'te yok"; done
grep -x "$AD.jar" <<<"$CP" >/dev/null || hata "cfg classpath'te $AD.jar yok"
JV=$(unzip -p "app/$AD.jar" application.properties | tr -d '\r' | sed -n 's/^app\.version=//p')
JN=$(unzip -p "app/$AD.jar" application.properties | tr -d '\r' | sed -n 's/^app\.name=//p')
[ "$JV" = "$SURUM" ] && [ "$JN" = "$AD" ] || hata "jar application.properties ($JN $JV) paketle uyuşmuyor ($AD $SURUM)"
echo "   classpath: $(printf '%s\n' $CP | wc -l) girdi, deps: $(printf '%s\n' $DEPS | wc -l) jar — tutarlı"

# ---------------------------------------------------------------------------------------------
cd "$WORK"
rm -f "$CIKTI/.kitapaktar-guncel.zip.tmp"
zip -qr -9 "$CIKTI/.kitapaktar-guncel.zip.tmp" "$KLASOR"
mv "$CIKTI/.kitapaktar-guncel.zip.tmp" "$CIKTI/kitapaktar-guncel.zip"
printf '%s' "$SURUM" > "$CIKTI/kitapaktar-guncel.txt"
echo "== tamam: $CIKTI/kitapaktar-guncel.zip ($(wc -c < "$CIKTI/kitapaktar-guncel.zip") bayt; açılmış klasör $(du -sk "$KLASOR" | cut -f1) KB, $(find "$KLASOR" -type f | wc -l) dosya)"
