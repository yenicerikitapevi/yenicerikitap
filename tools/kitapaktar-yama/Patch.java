import net.bytebuddy.jar.asm.*;
import java.nio.file.*;
import java.util.*;

/** kitapekapp 1.4.2 → 1.4.5: 500 seçeneği açılır, 1000 yerine "Sınırsız" (100000) gelir; yazılar LimitText ile;
 *  filigran temizliği WmAlign ile (şablon her görselde hizalanır);
 *  1.4.6: sunucunun sayfa yanıtındaki "bekle (dakika)" değeri kullanılır (saatlik aktarım sınırı);
 *  1.4.7: her taranan sayfa günlüğe yazılır (sitede olan kitaplar atlanırken uygulama donmuş görünmesin);
 *  1.4.8: NadirKitap liste sayfası açılamazsa (ör. HTTP 504) bekleyip yeniden denenir; aktarım durursa kısa Türkçe mesaj;
 *  1.4.11: NadirKitap istekleri sınırlayınca ekrana açık mesaj yazılır (uygulama zaten bekleyip yeniden dener);
 *  1.4.9: her liste sayfasındaki tüm ürün kodları (ürün türü ve toplam sayfayla) sunucuya bildirilir (satılanları bulmak için);
 *  1.4.13: "Satılanları Kontrol Et" düğmesi (SoldCheck): yalnızca liste sayfaları taranır, ürün açılmaz/gönderilmez (LimitText.pageItems);
 *  1.5.0: uygulamanın adı "kitapaktar" (pencere başlığı ve alt bilgi), gömülü varsayılan giriş bilgileri boş;
 *         yan panel düzeni (SidePanels: solda giriş ve ayarlar, sağda işlem düğmeleri ve günlük);
 *         uygulama kimliği ve adres alanı NadirKitap'a bağlı değil (TEXTS: "Kitap Aktarım", "Kitapların Çekileceği Adres"). */
public class Patch {
    static final String H = "com/netarti/nkapp/ui/LimitText";
    static final String SC = "com/netarti/nkapp/ui/SoldCheck";
    static final String SP = "com/netarti/nkapp/ui/SidePanels";
    /** 1.5.0: ekranda görünen eski ad → yeni ad (yalnızca metinler; Java paket ve sınıf adları DEĞİŞMEZ, kayıtlı ayarlar paket adına bağlı) */
    static final String OLD_NAME = "kitapekapp", NEW_NAME = "kitapaktar";
    static final String OLD_UPPER = "KİTAPEKAPP", NEW_UPPER = "KİTAPAKTAR";   // üst şerit başlığı Türkçe büyük harfle
    static boolean hasOldName(String s) { return s.contains(OLD_NAME) || s.contains(OLD_UPPER); }
    static String rename(String s) { return s.replace(OLD_NAME, NEW_NAME).replace(OLD_UPPER, NEW_UPPER); }
    /** 1.5.0: ekranda görünen metinler (ad değişikliğinden SONRAKİ hâliyle anahtar → yeni metin). Uygulama ileride başka kaynaklardan
     *  aktarım için de kullanılabilsin diye kimliğinde ve adres alanında "NadirKitap" / "mağaza kodu" geçmez; alanın işlevi aynı
     *  (NadirKitap mağaza adresini ya da kodunu kabul eder). Yalnızca NkUploaderApp ve NkUploaderApp$1 (ldc ve birleştirme tarifleri). */
    static final Map<String, String> TEXTS = new LinkedHashMap<>();
    static {
        TEXTS.put("kitapaktar — Satıcı Alt Dükkan & NadirKitap Aktarım Uygulaması", "kitapaktar — Kitap Aktarım Uygulaması");
        TEXTS.put("KİTAPAKTAR — ALT DÜKKAN & NADİRKİTAP AKTARIM ARACI", "KİTAPAKTAR — KİTAP AKTARIM ARACI");
        TEXTS.put("Kullanıcı adı ve şifrenizle giriş yapın, NadirKitap mağaza kodunuzu veya bağlantınızı girerek kitaplarınızı alt dükkanınıza aktarın.",
                  "Kullanıcı adı ve şifrenizle giriş yapın, kitapların çekileceği adresi girerek kitaplarınızı alt dükkanınıza aktarın.");
        TEXTS.put("1. Satıcı Girişi ve NadirKitap Mağaza Bilgisi", "1. Satıcı Girişi ve Kitapların Çekileceği Adres");
        TEXTS.put("NadirKitap Kodu veya Bağlantısı:", "Kitapların Çekileceği Adres:");
        TEXTS.put("Örn: https://www.nadirkitap.com/umay-sahaf-sahaf348635.html veya 348635", "Örn: https://www.nadirkitap.com/magazaniz-sahaf123.html");
        TEXTS.put("Örn: umaysahaf", "Örn: kullaniciadiniz");
        TEXTS.put("NadirKitap Bilgisi Gerekli", "Adres Gerekli");
        TEXTS.put("Lütfen NadirKitap mağaza kodunuzu (örn: 348635) veya mağaza bağlantınızı (URL) girin.", "Lütfen kitapların çekileceği adresi girin.");
        TEXTS.put("kitapaktar Alt Dükkan Entegrasyonu v\u0001  |  Sunucu: \u0001", "kitapaktar Kitap Aktarım Uygulaması v\u0001  |  Sunucu: \u0001");
        TEXTS.put("Alt Dükkan: \u0001  |  NK Mağaza Kodu: \u0001  |  Dükkandaki Mevcut Kitap: \u0001", "Alt Dükkan: \u0001  |  Kaynak: \u0001  |  Dükkandaki Mevcut Kitap: \u0001");
        TEXTS.put("Giriş başarılı -> Alt Dükkan: \u0001 (NadirKitap Mağaza Kodu: \u0001)", "Giriş başarılı -> Alt Dükkan: \u0001 (Kaynak: \u0001)");
    }
    static final Set<String> TEXTS_USED = new HashSet<>();
    /** Ad değişikliği + TEXTS; değişmediyse null */
    static String newText(String s) {
        String r = rename(s), t = TEXTS.get(r);
        if (t != null) { TEXTS_USED.add(r); r = t; }
        return r.equals(s) ? null : r;
    }
    static int changes = 0;
    static boolean apiErrorDone = false;

    public static void main(String[] a) throws Exception {
        Path root = Path.of(a[0]);
        patch(root.resolve("com/netarti/nkapp/ui/NkUploaderApp.class"));
        patch(root.resolve("com/netarti/nkapp/ui/NkUploaderApp$1.class"));
        patch(root.resolve("com/netarti/nkapp/ui/NkUploaderApp$2.class"));
        patch(root.resolve("com/netarti/nkapp/ui/NkUploaderApp$2$1.class"));
        patch(root.resolve("com/netarti/nkapp/core/UploadClient.class"));
        patch(root.resolve("com/netarti/nkapp/utility/ImageUtil.class"));
        patch(root.resolve("com/netarti/nkapp/core/UploadProcessor.class"));
        patch(root.resolve("com/netarti/nkapp/core/UploadHelper.class"));
        if (!apiErrorDone) throw new IllegalStateException("UploadHelper: sunucu hata kodu çağrısı bulunamadı");
        System.out.println("TOPLAM DEĞİŞİKLİK: " + changes);
        // Metinlerden biri bulunamadıysa (taban jar farklı) sessizce eski metinle devam etme
        Set<String> missing = new LinkedHashSet<>(TEXTS.keySet()); missing.removeAll(TEXTS_USED);
        if (!missing.isEmpty()) throw new IllegalStateException("Değiştirilecek metin bulunamadı: " + missing);
    }

    static void log(String s) { changes++; System.out.println("  " + s); }

    static void patch(Path f) throws Exception {
        System.out.println(f.getFileName());
        ClassReader cr = new ClassReader(Files.readAllBytes(f));
        String cls = cr.getClassName();
        // NkUploaderApp ve NkUploaderApp$1 sabit havuzu sıfırdan kurulur (1.5.0): eski ad/metinler ve gömülü giriş bilgileri
        // kullanılmayan sabit olarak da kalmasın
        ClassWriter cw = cls.equals("com/netarti/nkapp/ui/NkUploaderApp") || cls.equals("com/netarti/nkapp/ui/NkUploaderApp$1")
            ? new ClassWriter(ClassWriter.COMPUTE_MAXS) : new ClassWriter(cr, ClassWriter.COMPUTE_MAXS);
        cr.accept(new ClassVisitor(Opcodes.ASM9, cw) {
            public MethodVisitor visitMethod(int acc, String name, String desc, String sig, String[] ex) {
                MethodVisitor mv = super.visitMethod(acc, name, desc, sig, ex);
                return new MethodVisitor(Opcodes.ASM9, mv) {
                    boolean enableNext = false, unlimitedNext = false, idleNext = false;
                    boolean batchPostNext = false, waitMsgNext = false, resumeMsgNext = false, pageMsgNext = false, failMsgNext = false;
                    final boolean failLambda = cls.endsWith("NkUploaderApp$2") && name.equals("lambda$failed$6");
                    final boolean batchMethod = cls.endsWith("UploadClient") && name.equals("a")
                        && desc.equals("(Lcom/netarti/nkapp/dto/ProductsBatchRequest;Ljava/lang/String;Lcom/netarti/nkapp/enums/ProductType;I)Ljava/lang/Integer;");
                    final boolean nkApp = cls.equals("com/netarti/nkapp/ui/NkUploaderApp");
                    final boolean textCls = nkApp || cls.equals("com/netarti/nkapp/ui/NkUploaderApp$1");   // ekran metinleri (ad + TEXTS)
                    final boolean credMethod = nkApp && name.equals("loadSavedCredentials");
                    boolean credDefaultNext = false;
                    // Sunucu yanıtı success=false: hata penceresinde ham kod (ör. MISSING_NK_CODE) yerine sunucunun Türkçe mesajı (1.5.0)
                    final boolean apiCheck = cls.equals("com/netarti/nkapp/core/UploadHelper") && name.equals("a")
                        && desc.equals("(Lokhttp3/Response;Ljava/lang/String;Ljava/lang/String;Lcom/netarti/nkapp/dto/ApiResponse;)V");
                    final boolean stageMethod = cls.endsWith("UploadProcessor") && name.equals("a") && desc.startsWith("(Lcom/netarti/nkapp/core/UploadProcessor$CategoryStage;Lcom/netarti/nkapp/enums/PageMode;III");

                    public void visitCode() {
                        super.visitCode();
                        if (cls.endsWith("UploadProcessor") && name.equals("a")
                                && desc.equals("(Ljava/lang/String;Ljava/lang/String;Lcom/netarti/nkapp/exception/RateLimitException;Lcom/netarti/nkapp/enums/NkRequestType;JJ)V")) {
                            // NadirKitap istekleri sınırladı: ekrana açık bir mesaj (1.4.11)
                            log("engel bildirimi → LimitText.rateLimited");
                            super.visitVarInsn(Opcodes.ALOAD, 3);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "rateLimited", "(Ljava/lang/Object;)V", false);
                        }
                        if (stageMethod) {
                            // Önceki bölümün (ör. Kitap&Dergi) son sayfasında gelen bekleme, sonraki bölüm başlamadan uygulanır
                            log("bölüm başında bekleyen saatlik bekleme → LimitText.pendingWaitStart/End");
                            super.visitVarInsn(Opcodes.ALOAD, 11);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pendingWaitStart", "(Lcom/netarti/nkapp/ui/ProgressSink;)J", false);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, "com/netarti/nkapp/core/UploadProcessor", "a", "(J)V", false);
                            super.visitVarInsn(Opcodes.ALOAD, 11);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pendingWaitEnd", "(Lcom/netarti/nkapp/ui/ProgressSink;)V", false);
                        }
                    }

                    public void visitFieldInsn(int op, String owner, String fname, String fdesc) {
                        super.visitFieldInsn(op, owner, fname, fdesc);
                        // Bekleme mesajları ("Sunucu bağlantısı tekrar kuruluyor" yerine saatlik sınır açıklaması)
                        if (stageMethod && op == Opcodes.GETSTATIC && owner.equals("com/netarti/nkapp/utility/UiMessage")) {
                            if (fname.equals("v")) waitMsgNext = true;
                            if (fname.equals("w")) resumeMsgNext = true;
                        }
                        // updateControlStates: 500/1000 her zaman kapatılıyordu → 25/250 gibi yalnızca aktarım sürerken kapalı
                        if (op == Opcodes.GETFIELD && name.equals("updateControlStates") && (fname.equals("limit500Btn") || fname.equals("limit1000Btn"))) idleNext = true;
                    }

                    public void visitVarInsn(int op, int var) {
                        if (failLambda && failMsgNext && op == Opcodes.ASTORE && var == 2) {
                            failMsgNext = false; log("aktarım hatası mesajı → LimitText.shortError");
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "shortError", "(Ljava/lang/String;)Ljava/lang/String;", false);
                        }
                        super.visitVarInsn(op, var);
                    }

                    public void visitLdcInsn(Object v) {
                        if (credMethod && credDefaultNext && v instanceof String) {
                            // 1.5.0: Preferences.get(anahtar, varsayılan) → varsayılan boş (koda gömülü giriş bilgileri kaldırıldı;
                            // kayıtlı değeri olanlar etkilenmez)
                            credDefaultNext = false; log("loadSavedCredentials: gömülü varsayılan değer → \"\"");
                            super.visitLdcInsn(""); return;
                        }
                        if (credMethod && ("ync_username".equals(v) || "ync_password".equals(v) || "ync_nk_input".equals(v))) credDefaultNext = true;
                        if (textCls && v instanceof String s && newText(s) != null) {
                            String r = newText(s);
                            log(name + ": metin \"" + s + "\" → \"" + r + "\"");
                            super.visitLdcInsn(r); return;
                        }
                        if (failLambda && "Bilinmeyen hata".equals(v)) failMsgNext = true;
                        if (stageMethod && "%s yükleniyor...".equals(v)) pageMsgNext = true;
                        if (v instanceof String s && name.equals("start") && cls.endsWith("NkUploaderApp")) {
                            switch (s) {
                                case "✓ 250 Kitap (Aktif)": log("etiket: 250 Kitap"); super.visitLdcInsn("250 Kitap"); return;
                                case "500 Kitap": enableNext = true; log("500 seçeneği açılıyor"); break;
                                case "1000 Kitap": enableNext = true; unlimitedNext = true; log("1000 → Sınırsız"); super.visitLdcInsn("Sınırsız"); return;
                                case "(Şu anda 250 kitaplık paket aktiftir; 500 ve 1000 seçenekleri pasiftir)":
                                    log("açıklama"); super.visitLdcInsn("(\"Sınırsız\" seçilirse mağazadaki tüm kitaplar aktarılır)"); return;
                            }
                        }
                        super.visitLdcInsn(v);
                    }

                    public void visitIntInsn(int op, int operand) {
                        if (unlimitedNext && op == Opcodes.SIPUSH && operand == 1000) {
                            unlimitedNext = false; log("değer 1000 → 100000");
                            super.visitLdcInsn(100000); return;
                        }
                        super.visitIntInsn(op, operand);
                    }

                    public void visitMethodInsn(int op, String owner, String mname, String mdesc, boolean itf) {
                        if (apiCheck && !apiErrorDone && op == Opcodes.INVOKEVIRTUAL && owner.equals("com/netarti/nkapp/dto/ApiResponse")
                                && mname.equals("error") && mdesc.equals("()Ljava/lang/String;")) {
                            apiErrorDone = true; log("sunucu hata yanıtı → LimitText.apiError (ham kod yerine sunucu mesajı)");
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "apiError", "(Lcom/netarti/nkapp/dto/ApiResponse;)Ljava/lang/String;", false);
                            return;
                        }
                        if (stageMethod && op == Opcodes.INVOKEVIRTUAL && owner.equals("com/netarti/nkapp/core/UploadProcessor") && mname.equals("a")
                                && mdesc.equals("(Ljava/lang/String;I)Lcom/netarti/nkapp/dto/SearchPageResult;")) {
                            // Liste sayfası: açılamazsa (NadirKitap 5xx / bağlantı) bekleyip yeniden dene, hemen aktarımı bitirme
                            // ayrıca sayfadaki tüm ürün kodları (türüyle) sunucuya bildirilir (1.4.9)
                            log("liste sayfası çekimi → LimitText.fetchPage (bekleyip yeniden dener, görülen kodları bildirir)");
                            super.visitVarInsn(Opcodes.ALOAD, 11);
                            super.visitVarInsn(Opcodes.ALOAD, 6);
                            super.visitVarInsn(Opcodes.ALOAD, 7);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "fetchPage", "(Ljava/lang/Object;Ljava/lang/String;ILcom/netarti/nkapp/ui/ProgressSink;Ljava/lang/String;Ljava/lang/String;)Ljava/lang/Object;", false);
                            super.visitTypeInsn(Opcodes.CHECKCAST, "com/netarti/nkapp/dto/SearchPageResult");
                            return;
                        }
                        if (stageMethod && op == Opcodes.INVOKEVIRTUAL && owner.equals("com/netarti/nkapp/core/UploadProcessor") && mname.equals("a")
                                && mdesc.startsWith("(Lcom/netarti/nkapp/dto/SearchPageResult;") && mdesc.endsWith(")Ljava/util/List;")) {
                            // Sayfadaki ürünlerin açılıp gönderilecek kitapların hazırlanması: Satılanları Kontrol Et'te atlanır (1.4.13)
                            log("sayfa ürünleri → LimitText.pageItems (Satılanları Kontrol Et'te ürün açılmaz)");
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pageItems",
                                "(Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;Ljava/lang/Object;)Ljava/util/List;", false);
                            return;
                        }
                        if (stageMethod && pageMsgNext && owner.equals("com/netarti/nkapp/ui/ProgressSink") && mname.equals("a") && mdesc.equals("(Ljava/lang/String;)V")) {
                            // "Kitap&Dergi yükleniyor..." durum yazısının hemen ardından: taranan sayfa günlüğe yazılır
                            pageMsgNext = false; log("her sayfa sonrası günlük satırı → LimitText.pageLog");
                            super.visitMethodInsn(op, owner, mname, mdesc, itf);
                            super.visitVarInsn(Opcodes.ALOAD, 11);
                            super.visitVarInsn(Opcodes.ILOAD, 5);
                            super.visitVarInsn(Opcodes.ALOAD, 18);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pageLog", "(Lcom/netarti/nkapp/ui/ProgressSink;ILjava/lang/Integer;)V", false);
                            return;
                        }
                        if (stageMethod && (waitMsgNext || resumeMsgNext) && owner.equals("com/netarti/nkapp/utility/UiMessage") && mname.equals("a")) {
                            super.visitMethodInsn(op, owner, mname, mdesc, itf);
                            super.visitInsn(Opcodes.POP);
                            if (waitMsgNext) {
                                waitMsgNext = false; log("bekleme mesajı → LimitText.pauseStart");
                                super.visitVarInsn(Opcodes.ALOAD, 22);
                                super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pauseStart", "(Ljava/lang/Integer;)Ljava/lang/String;", false);
                            } else {
                                resumeMsgNext = false; log("devam mesajı → LimitText.pauseEnd");
                                super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "pauseEnd", "()Ljava/lang/String;", false);
                            }
                            return;
                        }
                        if (batchMethod && op == Opcodes.INVOKEVIRTUAL && owner.equals("com/netarti/nkapp/core/UploadHelper") && mname.equals("a")
                                && mdesc.equals("(Lokhttp3/Request;Ljava/lang/String;Lcom/netarti/nkapp/core/UploadHelper$Handler;)Ljava/lang/Object;")) {
                            batchPostNext = true;
                        }
                        if (op == Opcodes.INVOKESTATIC && name.equals("removeWatermarkBytes") && owner.equals("com/netarti/nkapp/utility/ImageUtil") && mname.equals("cleanWatermark")) {
                            log("removeWatermarkBytes: cleanWatermark → WmAlign.clean");
                            super.visitMethodInsn(op, "com/netarti/nkapp/utility/WmAlign", "clean", mdesc, false); return;
                        }
                        if (enableNext && mname.equals("setDisable") && owner.equals("javafx/scene/control/ToggleButton")) {
                            enableNext = false; log("setDisable(true) → false");
                            super.visitInsn(Opcodes.POP); super.visitInsn(Opcodes.ICONST_0);
                        }
                        super.visitMethodInsn(op, owner, mname, mdesc, itf);
                    }

                    public void visitInsn(int op) {
                        if (op == Opcodes.RETURN && cls.endsWith("ui/NkUploaderApp") && name.equals("start") && desc.equals("(Ljavafx/stage/Stage;)V")) {
                            // Pencere kurulunca "Satılanları Kontrol Et" düğmesi eklenir (1.4.13)
                            log("start sonu → SoldCheck.install");
                            super.visitVarInsn(Opcodes.ALOAD, 0);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, SC, "install", "(Ljava/lang/Object;)V", false);
                            // Ardından yan panel düzeni (1.5.0): SoldCheck'in eklediği satır da yeni düzene taşınır
                            log("start sonu → SidePanels.install");
                            super.visitVarInsn(Opcodes.ALOAD, 0);
                            super.visitVarInsn(Opcodes.ALOAD, 1);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, SP, "install", "(Ljava/lang/Object;Ljava/lang/Object;)V", false);
                        }
                        if (op == Opcodes.RETURN && cls.endsWith("ui/NkUploaderApp") && name.equals("updateControlStates")) {
                            log("updateControlStates sonu → SoldCheck.update");
                            super.visitVarInsn(Opcodes.ALOAD, 0);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, SC, "update", "(Ljava/lang/Object;)V", false);
                        }
                        if (batchMethod && batchPostNext && op == Opcodes.POP) {
                            batchPostNext = false; log("sayfa yanıtı (bekle dakikası) saklanıyor → LimitText.rememberPause");
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "rememberPause", "(Ljava/lang/Object;)V", false); return;
                        }
                        if (batchMethod && op == Opcodes.ARETURN) {
                            // Seçilen kitap sınırı (25/250/500) dolduysa beklemeye gerek yok: aktarım zaten bitiyor
                            log("dönüş değeri → LimitText.withPause");
                            super.visitVarInsn(Opcodes.ALOAD, 0);
                            super.visitFieldInsn(Opcodes.GETFIELD, "com/netarti/nkapp/core/UploadClient", "limitReached", "Z");
                            super.visitVarInsn(Opcodes.ALOAD, 0);
                            super.visitFieldInsn(Opcodes.GETFIELD, "com/netarti/nkapp/core/UploadClient", "currentRunUploaded", "Ljava/util/concurrent/atomic/AtomicInteger;");
                            super.visitMethodInsn(Opcodes.INVOKEVIRTUAL, "java/util/concurrent/atomic/AtomicInteger", "get", "()I", false);
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "withPause", "(Ljava/lang/Integer;ZI)Ljava/lang/Integer;", false);
                        }
                        if (idleNext && op == Opcodes.ICONST_1) {
                            idleNext = false; log("updateControlStates: setDisable(true) → setDisable(!idle)");
                            super.visitInsn(Opcodes.ICONST_1); super.visitVarInsn(Opcodes.ILOAD, 1); super.visitInsn(Opcodes.ISUB); return;
                        }
                        if (op == Opcodes.DDIV && cls.endsWith("NkUploaderApp$2") && name.equals("lambda$call$1")) {
                            log("ilerleme oranı → LimitText.ratio");
                            super.visitMethodInsn(Opcodes.INVOKESTATIC, H, "ratio", "(DD)D", false); return;
                        }
                        super.visitInsn(op);
                    }

                    public void visitInvokeDynamicInsn(String n, String d, Handle bsm, Object... args) {
                        if (textCls && bsm.getName().equals("makeConcatWithConstants") && args.length > 0
                                && args[0] instanceof String r0 && newText(r0) != null) {
                            // 1.5.0: alt bilgi "kitapekapp Alt Dükkan Entegrasyonu v…" → "kitapaktar Kitap Aktarım Uygulaması v…",
                            // bağlantı durumu ve giriş günlüğündeki "NK Mağaza Kodu" → "Kaynak"
                            String r1 = newText(r0);
                            log(name + ": metin \"" + r0.replace("\u0001", "{}") + "\" → \"" + r1.replace("\u0001", "{}") + "\"");
                            Object[] a2 = args.clone(); a2[0] = r1;
                            super.visitInvokeDynamicInsn(n, d, bsm, a2); return;
                        }
                        if (bsm.getName().equals("makeConcatWithConstants") && args.length > 0) {
                            String r = String.valueOf(args[0]);
                            String target = null;
                            if (r.startsWith("Aktarım başlatılıyor... Hedef Limit:") && d.equals("(ILjava/lang/String;Ljava/lang/String;)Ljava/lang/String;")) target = "startLog";
                            else if (r.startsWith("▶ \u0001 Kitabı") && d.equals("(I)Ljava/lang/String;")) target = "button";
                            else if (r.startsWith("Hazır. Giriş yaptıktan sonra \u0001") && d.equals("(I)Ljava/lang/String;")) target = "ready";
                            else if (r.startsWith("Hedef çekim limiti:") && d.equals("(I)Ljava/lang/String;")) target = "target";
                            else if (r.startsWith("Aktarım tamamlandı! Seçilen") && d.equals("(IILjava/lang/String;)Ljava/lang/String;")) target = "done";
                            else if (r.equals("\u0001 (Limit: \u0001 Kitap)") && d.equals("(Ljava/lang/String;I)Ljava/lang/String;")) target = "withLimit";
                            else if (r.equals(" / \u0001") && d.equals("(I)Ljava/lang/String;") && cls.endsWith("UploadClient")) target = "slash";
                            if (target != null) {
                                log(name + ": \"" + r.replace("\u0001", "{}") + "\" → LimitText." + target);
                                super.visitMethodInsn(Opcodes.INVOKESTATIC, H, target, d, false); return;
                            }
                        }
                        super.visitInvokeDynamicInsn(n, d, bsm, args);
                    }
                };
            }
        }, 0);
        Files.write(f, cw.toByteArray());
    }
}
