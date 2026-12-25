FROM eclipse-temurin:17-jdk AS watermark-build
WORKDIR /build
# Sunucuda görsel temizliği: aktarım uygulamasının güncel paketindeki temizleyici (sürüm adı sabit yazılmaz)
COPY downloads/ ./downloads/
COPY tools/server-watermark/WatermarkCli.java ./
RUN set -e; z=$(ls downloads/kitapaktar-*-guncelleme.zip | sort -V | tail -1); echo "temizleyici: $z"; \
    mkdir x && cd x && jar xf "../$z" && cd .. && cp x/app/kitapaktar.jar cleaner.jar \
    && javac -encoding UTF-8 --release 17 -cp cleaner.jar WatermarkCli.java \
    && jar cf runner.jar WatermarkCli.class

# Aktarım uygulaması (kitapaktar) TEK indirme dosyası: GitHub'daki 1.4.2 tam paketi indirilir, tools/kitapaktar-yama/paketle.sh
# gereksiz dosyaları (test jar'ları, WebView/Media DLL'leri, JDK araçları, Windows dışı sürücüler) silip downloads/ içindeki en yeni
# kitapaktar-<sürüm>-guncelleme.zip ile kitapaktar-<sürüm>/ klasörünü kurar → /downloads/kitapaktar-guncel.zip (+ .txt sürüm).
# Release adı ve zip içindeki klasör adı (kitapekapp-1.4.2) değişmez. İndirme ya da betik başarısız olursa yapı durmaz
# (paket üretilmez, Satıcı Paneli eski "1.4.2 + güncelleme" düğmelerine döner).
# Adresler sırayla denenir: önce yalnızca bu dosyayı barındıran herkese açık dağıtım deposu (kod deposu gizli olsa da girişsiz
# indirilir), sonra kod deposunun eski Release'i (depo herkese açıkken çalışır).
FROM alpine:3.20 AS app-bundle
ARG KITAPEKAPP_BASE_URLS="https://github.com/yenicerikitapevi/kitapaktar-dagitim/releases/download/kitapekapp-v1.4.2/kitapekapp-1.4.2-dagitim.zip https://github.com/yenicerikitapevi/yenicerikitap/releases/download/kitapekapp-v1.4.2/kitapekapp-1.4.2-dagitim.zip"
RUN apk add --no-cache bash curl unzip zip
COPY downloads/ /src/
COPY tools/kitapaktar-yama/paketle.sh /paketle.sh
# Adımlar && ile bağlı: herhangi biri başarısız olursa paket dosyaları silinir ve yapı sürer.
RUN mkdir -p /out && cd /tmp \
    && { upd=$(ls /src/kitapaktar-*-guncelleme.zip | sort -V | tail -1) \
         && { ok=; for u in $KITAPEKAPP_BASE_URLS; do echo "tam paket: $u"; if curl -fsSL --retry 3 -o base.zip "$u"; then ok=1; break; fi; done; [ -n "$ok" ]; } \
         && bash /paketle.sh base.zip "$upd" /out /tmp/pk; } \
    || { echo "UYARI: aktarim uygulamasi tam paketi hazirlanamadi"; rm -f /out/kitapaktar-guncel.* /out/.kitapaktar-guncel.zip.tmp; }; \
    rm -rf /tmp/base.zip /tmp/pk; ls -la /out

FROM php:8.2-apache

# Install SQLite and PDO extensions
RUN mkdir -p /usr/share/man/man1 && apt-get update && apt-get install -y \
    libsqlite3-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    default-jre-headless libslf4j-java libcommons-lang3-java \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_sqlite pdo_mysql gd exif opcache \
    && a2enmod rewrite headers expires deflate \
    && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

# Kapak resmi ve toplu kitap (aktarım uygulaması) yüklemeleri için PHP boyut sınırları
RUN printf "upload_max_filesize=64M\npost_max_size=64M\nmax_file_uploads=50\nmemory_limit=256M\nmax_execution_time=180\n" > /usr/local/etc/php/conf.d/uploads.ini
# PHP hataları ziyaretçiye/uygulamaya gösterilmez, Render loglarına (stderr) yazılır (JSON yanıtlar bozulmasın)
RUN printf "display_errors=Off\ndisplay_startup_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\nerror_reporting=E_ALL & ~E_DEPRECATED & ~E_STRICT\n" > /usr/local/etc/php/conf.d/errors.ini

# OPcache: PHP dosyaları her istekte yeniden derlenmez (~20 ms/istek kazanç). Uygulama çalışırken PHP dosyası yazmaz
# (kod yalnızca imajla gelir, her deploy yeni imaj kurar), bu yüzden dosya değişikliği denetimi kapalı (validate_timestamps=0).
RUN printf "opcache.enable=1\nopcache.enable_cli=0\nopcache.memory_consumption=64\nopcache.interned_strings_buffer=8\nopcache.max_accelerated_files=10000\nopcache.validate_timestamps=0\n" > /usr/local/etc/php/conf.d/opcache-perf.ini

# Apache (prefork) eşzamanlı işlem sınırı: 512 MB'lık Render starter sunucusunda Debian varsayılanı (150 işlem) bellek tükenmesine
# (OOM, kapsayıcının yeniden başlaması) yol açabilir. Her PHP işlemi en fazla memory_limit=256M kullanabilir; tipik istek
# 20-40 MB, ağır yönetim sayfası 75-150 MB, görsel temizleyici (Java) ~100-150 MB. 16 işlem tipik yükte ~400 MB'ın altında kalır;
# fazlası kuyrukta bekler (hata almaz). Sınır çok düşük tutulmaz: giriş denemesi gecikmesi (sleep), blog/NadirKitap işleri gibi uzun
# süren istekler işlem tutar; hepsi dolarsa PayTR ödeme bildirimi de beklerdi. Boşta bekleyen bağlantıları mod_reqtimeout
# (Debian'da açık) keser. MaxConnectionsPerChild: işlemler ara sıra yenilenir (bellek sızıntısı birikmez).
RUN printf "<IfModule mpm_prefork_module>\n    StartServers 2\n    MinSpareServers 2\n    MaxSpareServers 6\n    ServerLimit 16\n    MaxRequestWorkers 16\n    MaxConnectionsPerChild 500\n</IfModule>\n" > /etc/apache2/conf-available/zz-prefork-limits.conf \
    && a2enconf zz-prefork-limits

# Fotoğraftan kitap tanıma (ISBN yardımcısı) için PHP paketleri: Anthropic SDK + Guzzle
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip git && rm -rf /var/lib/apt/lists/*

# Copy project files
COPY . /var/www/html/
WORKDIR /var/www/html
COPY --from=watermark-build /build/runner.jar /opt/watermark/runner.jar
COPY --from=watermark-build /build/cleaner.jar /opt/watermark/cleaner.jar
COPY --from=app-bundle /out/ /var/www/html/downloads/
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Set permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

# Render kalıcı diski (/var/data) çalışma anında bağlanır; Apache'nin (www-data) yazabilmesi için izinleri başlangıçta ver
CMD ["sh", "-c", "mkdir -p /var/data && chown -R www-data:www-data /var/data && exec apache2-foreground"]
