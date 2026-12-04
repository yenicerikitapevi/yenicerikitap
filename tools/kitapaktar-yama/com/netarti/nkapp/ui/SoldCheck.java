package com.netarti.nkapp.ui;

import com.netarti.nkapp.core.NkPageFetcher;
import com.netarti.nkapp.core.UploadClient;
import com.netarti.nkapp.core.UploadProcessor;
import com.netarti.nkapp.enums.PageMode;
import com.netarti.nkapp.enums.ProductType;
import com.netarti.nkapp.parser.ProductListParserV2;
import com.netarti.nkapp.parser.ProductParserV2;
import javafx.application.Platform;
import javafx.concurrent.Task;
import javafx.scene.control.Alert;
import javafx.scene.control.Button;
import javafx.scene.control.ButtonType;
import javafx.scene.control.Label;
import javafx.scene.control.ProgressBar;
import javafx.scene.control.Tooltip;
import javafx.geometry.Pos;
import javafx.scene.layout.HBox;
import javafx.scene.layout.Pane;
import javafx.scene.layout.Priority;
import javafx.scene.layout.Region;

import java.util.concurrent.atomic.AtomicBoolean;

/**
 * "Satılanları Kontrol Et" (1.4.13). NadirKitap'ta satılan kitapların sitede de satıştan kalkması için mağazanın
 * NadirKitap liste sayfalarını (Kitap & Dergi ve Sanat & Koleksiyon, 1..son sayfa) baştan sona tarar ve her sayfadaki
 * ürün kodlarını siteye bildirir (LimitText.reportSeen → /pbatch/{mağaza}/seen). Ürün detay sayfası açılmaz, fotoğraf
 * indirilmez, siteye kitap gönderilmez. Tarama normal aktarımın kodunu (UploadProcessor) kullanır: aktarım kaydı
 * (/start, /finish), NadirKitap engelinde bekleme, sayfa açılamazsa yeniden deneme ve Durdur düğmesi aynen çalışır.
 * Bitince sunucunun /sync-sold yanıtı gösterilir (görünmeyen kitaplar satıcının onayını bekler; bu yolla bulunanlar
 * sunucuda hiçbir zaman kendiliğinden düşürülmez).
 */
public final class SoldCheck {
    public static final String BUTTON_TEXT = "Satılanları Kontrol Et";
    private static volatile Button button;
    private SoldCheck() {}

    /** NkUploaderApp.start sonunda çağrılır: düğme, mevcut aktarım düğmelerinin yanına eklenir */
    public static void install(Object appObj) {
        try {
            NkUploaderApp app = (NkUploaderApp) appObj;
            Button start = (Button) field(app, "startUploadButton");
            Button b = new Button("✔ " + BUTTON_TEXT);
            b.setStyle("-fx-background-color: #0d6efd; -fx-text-fill: white; -fx-font-weight: bold; -fx-font-size: 13px; -fx-padding: 8 16 8 16; -fx-background-radius: 6; -fx-cursor: hand;");
            b.setTooltip(new Tooltip("Yalnızca NadirKitap liste sayfalarını tarar (kitap aktarmaz, fotoğraf indirmez).\n"
                + "Bitince NadirKitap'ta artık görünmeyen (satılmış) kitaplar Satıcı Paneli'nde onayınızı bekler."));
            b.setOnAction(e -> run(app));
            b.setMinWidth(Region.USE_PREF_SIZE);
            Label hint = new Label("NadirKitap'ta satılan kitapları bulur: yalnızca mağazanızın liste sayfalarını tarar, kitap aktarmaz. "
                + "Bitince satılmış görünen kitaplar Satıcı Paneli'nde onayınızı bekler.");
            hint.setWrapText(true);
            hint.setStyle("-fx-text-fill: #555; -fx-font-size: 11px;");
            HBox.setHgrow(hint, Priority.ALWAYS);
            HBox line = new HBox(12, b, hint);
            line.setAlignment(Pos.CENTER_LEFT);
            // Aktarım düğmelerinin satırı zaten dolu: düğme hemen altına kendi satırında eklenir
            Pane row = (Pane) start.getParent();
            Pane box = (Pane) row.getParent();
            box.getChildren().add(box.getChildren().indexOf(row) + 1, line);
            button = b;
            update(app);
        } catch (Throwable t) {
            NkUploaderApp.log.warn("Satılanları Kontrol Et düğmesi eklenemedi: {}", t.toString());
        }
    }

    /** NkUploaderApp.updateControlStates sonunda çağrılır: giriş yapılmış ve aktarım yokken açık */
    public static void update(Object appObj) {
        Button b = button;
        if (b == null) return;
        try {
            NkUploaderApp app = (NkUploaderApp) appObj;
            b.setDisable(!(app.isConnected && app.idleFlag.get()));
        } catch (Throwable ignored) {
        }
    }

    static Object field(Object o, String name) throws ReflectiveOperationException {
        java.lang.reflect.Field f = NkUploaderApp.class.getDeclaredField(name);
        f.setAccessible(true);
        return f.get(o);
    }

    static void setField(Object o, String name, Object v) throws ReflectiveOperationException {
        java.lang.reflect.Field f = NkUploaderApp.class.getDeclaredField(name);
        f.setAccessible(true);
        f.set(o, v);
    }

    /** Bilgi penceresi; uzun sunucu mesajı satırlara sarılır (pencere ekran genişliğine taşmasın) */
    static void alert(String title, String text, Alert.AlertType type) {
        Alert a = new Alert(type, "", ButtonType.OK);
        a.setTitle(title);
        a.setHeaderText(null);
        Label l = new Label(text);
        l.setWrapText(true);
        l.setMaxWidth(560);
        l.setPrefWidth(560);
        a.getDialogPane().setContent(l);
        a.getDialogPane().setMinHeight(Region.USE_PREF_SIZE);
        a.setResizable(true);
        a.showAndWait();
    }

    /** Düğmeye basıldı (JavaFX iş parçacığı) */
    static void run(NkUploaderApp app) {
        try {
            if (!app.isConnected || app.connectedStoreCode == null) {
                app.appendLog("Önce kullanıcı adı ve şifrenizle giriş yapmalısınız.");
                alert("Uyarı", "Lütfen önce 'Giriş Yap ve Bağlan' butonuna tıklayarak alt dükkanınıza bağlanın.", Alert.AlertType.WARNING);
                return;
            }
            if (!app.idleFlag.get()) return;
            Alert ask = new Alert(Alert.AlertType.CONFIRMATION,
                "NadirKitap'taki mağazanızın (" + app.connectedStoreCode + ") TÜM liste sayfaları taranacak "
                + "(Kitap & Dergi ve Sanat & Koleksiyon) ve sayfalarda görülen kitaplar siteye bildirilecek.\n\n"
                + "Kitap aktarılmaz, fotoğraf indirilmez, sitedeki kitaplarınız değişmez. Büyük mağazalarda tarama uzun "
                + "sürebilir (her sayfa birkaç saniye); bu sırada uygulamayı kapatmayın.\n\n"
                + "Bitince NadirKitap'ta artık görünmeyen (satılmış görünen) kitaplar Satıcı Paneli'nde listelenir; "
                + "siz onaylayınca satıştan kalkar.\n\nTarama başlatılsın mı?",
                ButtonType.OK, ButtonType.CANCEL);
            ask.setTitle(BUTTON_TEXT);
            ask.setHeaderText(BUTTON_TEXT);
            java.util.Optional<ButtonType> r = ask.showAndWait();
            if (r.isEmpty() || r.get() != ButtonType.OK) return;
            startScan(app);
        } catch (Throwable e) {
            NkUploaderApp.log.error("Satılanları Kontrol Et başlatılamadı: {}", NkUploaderApp.stackTraceToString(e));
            alert("Hata", "Kontrol başlatılamadı: " + e, Alert.AlertType.ERROR);
        }
    }

    /** Onaydan sonra: aktarım başlatılırkenki gibi düğmeler ayarlanır ve tarama görevi arka planda başlar */
    static void startScan(NkUploaderApp app) {
        try {
            if (!app.idleFlag.get()) return;
            String user = ((javafx.scene.control.TextField) field(app, "usernameField")).getText().trim();
            String pass = ((javafx.scene.control.PasswordField) field(app, "passwordField")).getText().trim();
            String nk = ((javafx.scene.control.TextField) field(app, "nkStoreInputField")).getText().trim();
            java.lang.reflect.Method tok = NkUploaderApp.class.getDeclaredMethod("buildAuthToken", String.class, String.class, String.class, boolean.class);
            tok.setAccessible(true);
            String token = (String) tok.invoke(app, user, pass, nk, false);

            app.idleFlag.set(false);
            ((Button) field(app, "startUploadButton")).setDisable(true);
            ((Button) field(app, "stopUploadButton")).setDisable(false);
            ((ProgressBar) field(app, "progressBar")).setProgress(0);
            app.updateControlStates();
            app.appendLog(BUTTON_TEXT + " başlatıldı: NadirKitap mağaza " + app.connectedStoreCode
                + " liste sayfaları taranıyor (kitap aktarılmıyor). Durdurmak için 'Aktarımı Durdur'.");
            Task<String> task = new ScanTask(app, token);
            setField(app, "currentUploadTask", task); // Durdur düğmesi bu görevi iptal eder
            Thread t = new Thread(task, "sold-check-thread");
            t.setDaemon(true);
            t.start();
        } catch (Throwable e) {
            NkUploaderApp.log.error("Satılanları Kontrol Et başlatılamadı: {}", NkUploaderApp.stackTraceToString(e));
            restore(app);
            alert("Hata", "Kontrol başlatılamadı: " + e, Alert.AlertType.ERROR);
        }
    }

    static void restore(NkUploaderApp app) {
        try {
            app.idleFlag.set(true);
            ((Button) field(app, "startUploadButton")).setDisable(false);
            ((Button) field(app, "stopUploadButton")).setDisable(true);
            app.updateControlStates();
        } catch (Throwable ignored) {
        }
    }

    static void status(NkUploaderApp app, String s) {
        try { ((Label) field(app, "progressStatusLabel")).setText(s); } catch (Throwable ignored) {}
    }

    /** Ekran güncellemeleri: durum yazısı "Kitap & Dergi: sayfa X / Y tarandı", ilerleme çubuğu sayfa oranı */
    static final class Sink implements ProgressSink {
        final NkUploaderApp app;
        Sink(NkUploaderApp app) { this.app = app; }

        @Override public void a(String s) {
            if (s == null || s.endsWith("yükleniyor...")) return; // her sayfadan sonraki aktarım yazısı; yerine sayfa sayısı yazılır
            Platform.runLater(() -> status(app, s));
        }

        @Override public void a(int done, int total) {
            String type = LimitText.currentTypeLabel;
            Platform.runLater(() -> {
                try {
                    ProgressBar p = (ProgressBar) field(app, "progressBar");
                    if (total < 0) { p.setProgress(ProgressBar.INDETERMINATE_PROGRESS); return; }
                    p.setProgress(total == 0 ? 0 : Math.min(1.0, done / (double) total));
                    if (total > 1 || done > 0) status(app, type + ": sayfa " + done + " / " + total + " tarandı");
                } catch (Throwable ignored) {}
            });
        }

        @Override public void b(String s) {
            if (s == null) return;
            // Bölüm sonundaki "0 adet Kitap & Dergi yüklendi." aktarım yazısı kontrolde yanıltıcı
            java.util.regex.Matcher m = java.util.regex.Pattern.compile("^\\d+ adet (.+) yüklendi\\.$").matcher(s);
            String line = m.matches() ? m.group(1) + ": liste sayfaları tarandı."
                : s.endsWith(" yükleniyor...") ? s.substring(0, s.length() - " yükleniyor...".length()) + ": liste sayfaları taranıyor..." : s;
            Platform.runLater(() -> app.appendLog(line));
        }
    }

    /** Arka plan görevi: tarama + sunucudan sonuç */
    static final class ScanTask extends Task<String> {
        final NkUploaderApp app;
        final String token;
        ScanTask(NkUploaderApp app, String token) { this.app = app; this.token = token; }

        @Override protected String call() throws Exception {
            UploadClient client = app.uploadClient;
            client.a(token); // oturum başlıkları yenilenir (normal aktarımdaki gibi)
            client.maxBooksLimit = LimitText.SINIRSIZ;
            client.limitReached = false;
            AtomicBoolean cancel = new AtomicBoolean(false);
            Thread watcher = new Thread(() -> {
                while (!app.idleFlag.get() && !Thread.currentThread().isInterrupted()) {
                    try { Thread.sleep(200); } catch (InterruptedException e) { break; }
                }
                if (app.idleFlag.get()) cancel.set(true);
            }, "sold-check-cancel-watcher");
            watcher.setDaemon(true);
            watcher.start();

            Sink sink = new Sink(app);
            NkPageFetcher fetcher = new NkPageFetcher(app.okHttpClient);
            UploadProcessor processor = new UploadProcessor(fetcher, new ProductListParserV2(fetcher), new ProductParserV2(fetcher), client);
            sink.a("NadirKitap liste sayfaları taranıyor...");
            LimitText.beginScan();
            int sent, failed;
            try {
                // Tüm ürünler, 1..son sayfa; NadirKitap oturumu gerekmez (liste sayfaları herkese açık)
                processor.a(app.connectedStoreCode, PageMode.ALL, 1, 1, ProductType.ALL, cancel, sink, false);
            } finally {
                sent = LimitText.seenSent;
                failed = LimitText.seenFailed;
                LimitText.endScan();
                watcher.interrupt();
            }
            if (cancel.get() || isCancelled()) throw new com.netarti.nkapp.exception.UserCancelledException("Kontrol durduruldu.");
            String head = "Tarama bitti: " + sent + " liste sayfası siteye bildirildi"
                + (failed > 0 ? ", " + failed + " sayfa bildirilemedi (site bağlantısı)" : "") + ".";
            if (sent == 0) {
                return head + "\n\nHiçbir sayfa siteye bildirilemediği için satılanlar belirlenemedi. İnternet bağlantınızı kontrol edip "
                    + "'" + BUTTON_TEXT + "'e yeniden basın.";
            }
            String msg = client.syncSold();
            return head + "\n\n" + (msg == null ? "" : msg)
                + "\n\nSatılmış görünen kitaplar varsa sitedeki Satıcı Paneli'nde listelenir; kontrol edip onaylayınca satıştan kalkar.";
        }

        @Override protected void succeeded() {
            String msg = getValue();
            Platform.runLater(() -> {
                restore(app);
                try { ((ProgressBar) field(app, "progressBar")).setProgress(1); } catch (Throwable ignored) {}
                status(app, "Satılanları kontrol bitti.");
                app.appendLog(msg);
                alert(BUTTON_TEXT + " — Sonuç", msg, Alert.AlertType.INFORMATION);
            });
        }

        @Override protected void cancelled() {
            Platform.runLater(() -> {
                restore(app);
                String s = "Kontrol durduruldu. Satılanların belirlenmesi için taramanın baştan sona tamamlanması gerekir; "
                    + "uygun bir zamanda '" + BUTTON_TEXT + "'e yeniden basın.";
                status(app, "Kontrol durduruldu.");
                app.appendLog(s);
            });
        }

        @Override protected void failed() {
            Throwable e = getException();
            Platform.runLater(() -> {
                restore(app);
                if (e instanceof com.netarti.nkapp.exception.UserCancelledException) {
                    String s = "Kontrol durduruldu. Satılanların belirlenmesi için taramanın baştan sona tamamlanması gerekir; "
                        + "uygun bir zamanda '" + BUTTON_TEXT + "'e yeniden basın.";
                    status(app, "Kontrol durduruldu.");
                    app.appendLog(s);
                    return;
                }
                NkUploaderApp.log.error("Satilanlari kontrol hatasi: {}", NkUploaderApp.stackTraceToString(e));
                String s = LimitText.errorBase(e == null ? null : e.getMessage())
                    + "\n\nKontrol yarıda kaldı; satılanlar belirlenmedi. Bir süre sonra '" + BUTTON_TEXT + "'e yeniden basın "
                    + "(tarama baştan başlar).";
                status(app, "Kontrol yarıda kaldı.");
                app.appendLog("Kontrol hatası: " + s);
                alert("Bilgi", s, Alert.AlertType.WARNING);
            });
        }
    }
}
