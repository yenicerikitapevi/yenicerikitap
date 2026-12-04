package com.netarti.nkapp.ui;

import javafx.geometry.Insets;
import javafx.geometry.Pos;
import javafx.geometry.Rectangle2D;
import javafx.scene.Node;
import javafx.scene.Parent;
import javafx.scene.Scene;
import javafx.scene.control.Button;
import javafx.scene.control.CheckBox;
import javafx.scene.control.Control;
import javafx.scene.control.Label;
import javafx.scene.control.Labeled;
import javafx.scene.control.ProgressBar;
import javafx.scene.control.RadioButton;
import javafx.scene.control.ScrollPane;
import javafx.scene.control.Spinner;
import javafx.scene.control.TextArea;
import javafx.scene.control.TextField;
import javafx.scene.control.ToggleButton;
import javafx.scene.layout.BorderPane;
import javafx.scene.layout.ColumnConstraints;
import javafx.scene.layout.FlowPane;
import javafx.scene.layout.GridPane;
import javafx.scene.layout.HBox;
import javafx.scene.layout.Pane;
import javafx.scene.layout.Priority;
import javafx.scene.layout.Region;
import javafx.scene.layout.VBox;
import javafx.stage.Screen;
import javafx.stage.Stage;

import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;

/**
 * Yan panel düzeni (1.5.0). Pencere kurulduktan sonra (NkUploaderApp.start sonu, SoldCheck.install'dan sonra) mevcut
 * denetimler yeni kaplara TAŞINIR; hiçbir denetim yeniden oluşturulmaz, olay bağları ve durum güncellemeleri aynen kalır.
 *
 * Sol panel (kaydırılabilir): 1. Satıcı Girişi ve NadirKitap Mağaza Bilgisi, 2. Çekilecek Kitap Sayısı, Raf Kodu ve
 * Yedekleme Ayarları. Sağ panel: işlem düğmeleri, durum yazısı, ilerleme çubuğu ve pencere boyunca uzayan günlük.
 * Pencere ekranın kullanılabilir alanına sığdırılır. Beklenen yapı bulunamazsa hiçbir şey değiştirilmez (eski düzen kalır);
 * yeniden düzenleme yarıda hata verirse eski düzen geri kurulur.
 */
public final class SidePanels {
    private SidePanels() {}

    static final String CARD = "-fx-background-color: #ffffff; -fx-border-color: #dcdde4; -fx-border-radius: 10; -fx-background-radius: 10;";
    static final String SUB_BOX = "-fx-background-color: #f8f9fc; -fx-border-color: #e4e6ef; -fx-border-radius: 8; -fx-background-radius: 8;";

    /** NkUploaderApp.start sonunda çağrılır (stage: start'ın Stage parametresi) */
    public static void install(Object appObj, Object stageObj) {
        Map<Pane, List<Node>> saved = new LinkedHashMap<>();
        List<Runnable> undo = new ArrayList<>();
        Scene scene0 = null;
        javafx.beans.value.ChangeListener<Number> widthListener = null;
        BorderPane root = null;
        Node oldTop = null, oldCenter = null;
        Insets oldHeaderPad = null;
        double oldHeaderSpacing = 0;
        VBox header = null;
        try {
            NkUploaderApp app = (NkUploaderApp) appObj;
            Stage stage = (Stage) stageObj;
            Scene scene = stage.getScene();
            scene0 = scene;
            root = (BorderPane) scene.getRoot();

            // ---- 1) Yapıyı bul ve doğrula (bu aşamada hiçbir şey değişmez) ----
            TextField user = (TextField) f(app, "usernameField");
            Control pass = (Control) f(app, "passwordField");
            TextField nk = (TextField) f(app, "nkStoreInputField");
            Button connect = (Button) f(app, "connectButton");
            Button openWeb = (Button) f(app, "openStoreWebButton");
            Button openDir = (Button) f(app, "openBackupDirButton");
            Label badge = (Label) f(app, "statusBadgeLabel");
            Label detail = (Label) f(app, "storeInfoDetailLabel");
            CheckBox shelf = (CheckBox) f(app, "shelfCodeCheckBox");
            Button nkLogin = (Button) f(app, "nkLoginButton");
            Label nkStatus = (Label) f(app, "nkLoginStatusLabel");
            CheckBox backup = (CheckBox) f(app, "localBackupCheckBox");
            CheckBox force = (CheckBox) f(app, "forceReuploadCheckBox");
            ToggleButton[] limits = {(ToggleButton) f(app, "limit25Btn"), (ToggleButton) f(app, "limit250Btn"),
                (ToggleButton) f(app, "limit500Btn"), (ToggleButton) f(app, "limit1000Btn")};
            RadioButton allPages = (RadioButton) f(app, "allPagesRadio");
            RadioButton rangePages = (RadioButton) f(app, "rangePagesRadio");
            Spinner<?> startSp = (Spinner<?>) f(app, "startPageSpinner");
            Spinner<?> endSp = (Spinner<?>) f(app, "endPageSpinner");
            RadioButton typeAll = (RadioButton) f(app, "typeAllRadio");
            RadioButton typeBook = (RadioButton) f(app, "typeBookRadio");
            RadioButton typeEph = (RadioButton) f(app, "typeEphemeraRadio");
            Button start = (Button) f(app, "startUploadButton");
            Button sync = (Button) f(app, "syncSoldButton");
            Button stop = (Button) f(app, "stopUploadButton");
            Label status = (Label) f(app, "progressStatusLabel");
            ProgressBar progress = (ProgressBar) f(app, "progressBar");
            TextArea log = (TextArea) f(app, "logTextArea");

            header = (VBox) root.getTop();
            VBox center = (VBox) root.getCenter();
            GridPane form = (GridPane) parent(user);
            VBox card1 = (VBox) parent(form);
            HBox statusBox = (HBox) parent(badge);
            HBox limitBox = (HBox) parent(limits[0]);
            VBox card2 = (VBox) parent(limitBox);
            HBox shelfRow = (HBox) parent(shelf);
            HBox backupRow = (HBox) parent(backup);
            HBox pageBox = (HBox) parent(allPages);
            HBox typeBox = (HBox) parent(typeAll);
            HBox optRow = (HBox) parent(pageBox);
            HBox btnRow = (HBox) parent(start);
            VBox card3 = (VBox) parent(btnRow);
            need(center.getChildren().equals(List.of(card1, card2, card3)), "orta alan 3 kart değil");
            need(parent(pass) == form && parent(nk) == form && parent(connect) == form, "giriş formu");
            need(parent(detail) == statusBox && parent(openWeb) == statusBox && parent(openDir) == statusBox, "bağlantı durumu satırı");
            for (ToggleButton t : limits) need(parent(t) == limitBox, "kitap sayısı düğmeleri");
            need(parent(nkLogin) == shelfRow && parent(nkStatus) == shelfRow, "raf kodu satırı");
            need(parent(force) == backupRow && parent(card2.getChildren().get(0)) == card2, "yedek satırı");
            need(parent(rangePages) == pageBox && parent(startSp) == pageBox && parent(endSp) == pageBox, "sayfa seçimi");
            need(parent(typeBook) == typeBox && parent(typeEph) == typeBox && parent(typeBox) == optRow, "ürün türü");
            need(parent(sync) == btnRow && parent(stop) == btnRow && parent(status) == btnRow, "işlem düğmeleri");
            need(parent(progress) == card3 && parent(log) == card3, "ilerleme/günlük");

            Label title1 = (Label) card1.getChildren().get(0);
            Label title2 = (Label) card2.getChildren().get(0);
            List<Label> formLabels = labels(form);
            need(formLabels.size() == 3, "giriş formu etiketleri");
            Label limitLabel = labels(limitBox).get(0);
            Label limitHint = labels(limitBox).get(1);
            Label pageLabel = labels(pageBox).get(0);
            Label dash = labels(pageBox).get(1);
            Label typeLabel = labels(typeBox).get(0);
            // "Satılanları Kontrol Et" satırı (SoldCheck.install ekler; yoksa düğmesiz devam edilir)
            Button soldBtn = null;
            Label soldHint = null;
            HBox soldLine = null;
            for (Node n : card3.getChildren()) {
                if (n instanceof HBox h && n != btnRow) {
                    for (Node c : h.getChildren()) {
                        if (c instanceof Button b && b.getText() != null && b.getText().contains(SoldCheck.BUTTON_TEXT)) { soldBtn = b; soldLine = h; }
                        else if (c instanceof Label l) soldHint = l;
                    }
                }
            }
            if (soldLine == null) soldHint = null;
            Label footer = root.getBottom() instanceof HBox fb && !fb.getChildren().isEmpty() && fb.getChildren().get(0) instanceof Label fl ? fl : null;

            // ---- 2) Eski düzen kaydedilir (hata olursa geri kurmak için) ----
            for (Pane p : new Pane[]{header, center, card1, form, statusBox, card2, limitBox, shelfRow, backupRow, optRow, pageBox, typeBox, card3, btnRow})
                saved.put(p, new ArrayList<>(p.getChildren()));
            if (soldLine != null) saved.put(soldLine, new ArrayList<>(soldLine.getChildren()));
            oldTop = header;
            oldCenter = center;
            oldHeaderPad = header.getPadding();
            oldHeaderSpacing = header.getSpacing();
            // Taşınan düğümlerin yerleşim kısıtları (GridPane/HBox/VBox satır-sütun, margin, hgrow: getProperties) ve
            // değiştirilen boyut/sarma/stil alanları da kaydedilir; geri kurulurken eski hücrelerine aynen döner
            for (List<Node> kids : saved.values()) for (Node n : kids) undo.add(snapshot(n));
            Label footer0 = footer;
            if (footer0 != null) undo.add(snapshot(footer0));
            for (Pane p : saved.keySet()) if (p != header) p.getChildren().clear();

            // ---- 3) Yeni düzen ----
            // Başlık bandı biraz inceltilir
            header.setPadding(new Insets(8, 18, 8, 18));
            header.setSpacing(2);
            for (Node n : header.getChildren()) if (n instanceof Label l) wrap(l);

            // 1. kart: giriş
            wrap(title1);
            GridPane g = new GridPane();
            g.setHgap(10);
            g.setVgap(4);
            ColumnConstraints c0 = new ColumnConstraints(), c1 = new ColumnConstraints();
            c0.setPercentWidth(50);
            c1.setPercentWidth(50);
            c0.setHgrow(Priority.ALWAYS);
            c1.setHgrow(Priority.ALWAYS);
            g.getColumnConstraints().addAll(c0, c1);
            for (Label l : formLabels) wrap(l);
            user.setPrefWidth(Region.USE_COMPUTED_SIZE);
            pass.setPrefWidth(Region.USE_COMPUTED_SIZE);
            user.setMaxWidth(Double.MAX_VALUE);
            pass.setMaxWidth(Double.MAX_VALUE);
            nk.setMaxWidth(Double.MAX_VALUE);
            g.add(formLabels.get(0), 0, 0);
            g.add(formLabels.get(1), 1, 0);
            g.add(user, 0, 1);
            g.add(pass, 1, 1);
            g.add(formLabels.get(2), 0, 2, 2, 1);
            fixed(connect);
            nk.setMinWidth(220);
            FlexRow nkRow = new FlexRow(8, nk, connect);
            nkRow.grow.add(nk);
            g.add(nkRow, 0, 3, 2, 1);
            GridPane.setMargin(formLabels.get(2), new Insets(4, 0, 0, 0));

            VBox statusCard = new VBox(6);
            statusCard.setStyle(SUB_BOX);
            statusCard.setPadding(new Insets(7, 12, 8, 12));
            fixed(openWeb);
            fixed(openDir);
            // Durum yazısı ve iki düğme: genişse tek satır, dar sol panelde düğmeler alt satıra iner
            FlowPane statusTop = new FlowPane(10, 6, badge, new HBox(8, openWeb, openDir));
            statusTop.setAlignment(Pos.CENTER_LEFT);
            fixed(badge);
            wrap(detail);
            statusCard.getChildren().addAll(statusTop, detail);
            card1.getChildren().addAll(title1, g, statusCard);

            // 2. kart: kitap sayısı, raf kodu, yedekleme, sayfa ve ürün türü
            wrap(title2);
            VBox limitCard = new VBox(6);
            limitCard.setStyle(limitBox.getStyle());
            limitCard.setPadding(new Insets(8, 12, 8, 12));
            fixed(limitLabel);
            FlowPane limitFlow = new FlowPane(8, 6);
            limitFlow.setAlignment(Pos.CENTER_LEFT);
            for (ToggleButton t : limits) { fixed(t); limitFlow.getChildren().add(t); }
            wrap(limitHint);
            limitCard.getChildren().addAll(limitLabel, limitFlow, limitHint);

            wrap(shelf);
            fixed(nkLogin);
            wrap(nkStatus);
            HBox nkLine = new HBox(8, nkLogin, nkStatus);
            nkLine.setAlignment(Pos.CENTER_LEFT);
            HBox.setHgrow(nkStatus, Priority.ALWAYS);
            nkLine.setPadding(new Insets(0, 0, 0, 22));
            VBox shelfBox = new VBox(4, shelf, nkLine);

            wrap(backup);
            wrap(force);
            VBox checks = new VBox(6, backup, force);

            VBox pageCard = new VBox(6);
            pageCard.setStyle(SUB_BOX);
            pageCard.setPadding(new Insets(7, 12, 8, 12));
            boldSmall(pageLabel);
            wrap(allPages);
            fixed(rangePages);
            fixed(dash);
            startSp.setPrefWidth(76);
            endSp.setPrefWidth(76);
            startSp.setMinWidth(Region.USE_PREF_SIZE);
            endSp.setMinWidth(Region.USE_PREF_SIZE);
            HBox range = new HBox(8, rangePages, startSp, dash, endSp);
            range.setAlignment(Pos.CENTER_LEFT);
            pageCard.getChildren().addAll(pageLabel, allPages, range);

            VBox typeCard = new VBox(6);
            typeCard.setStyle(SUB_BOX);
            typeCard.setPadding(new Insets(7, 12, 8, 12));
            boldSmall(typeLabel);
            FlowPane typeFlow = new FlowPane(14, 6);
            for (RadioButton r : new RadioButton[]{typeAll, typeBook, typeEph}) { fixed(r); typeFlow.getChildren().add(r); }
            typeCard.getChildren().addAll(typeLabel, typeFlow);

            // Sayfa seçimi ve ürün türü: geniş sol panelde yan yana, dar panelde alt alta (bkz. widths)
            HBox pageType = new HBox(10);
            VBox pageTypeStack = new VBox(8);
            VBox pageTypeHolder = new VBox();
            HBox.setHgrow(pageCard, Priority.ALWAYS);
            HBox.setHgrow(typeCard, Priority.ALWAYS);
            pageCard.setMaxWidth(Double.MAX_VALUE);
            typeCard.setMaxWidth(Double.MAX_VALUE);
            pageCard.setMinWidth(Region.USE_PREF_SIZE);
            card2.getChildren().addAll(title2, limitCard, shelfBox, checks, pageTypeHolder);

            for (VBox c : new VBox[]{card1, card2}) { c.setSpacing(8); c.setPadding(new Insets(10, 12, 12, 12)); }
            VBox left = new VBox(10, card1, card2);
            left.setPadding(new Insets(0, 4, 0, 0));
            ScrollPane leftScroll = new ScrollPane(left);
            leftScroll.setFitToWidth(true);
            leftScroll.setHbarPolicy(ScrollPane.ScrollBarPolicy.NEVER);
            leftScroll.setVbarPolicy(ScrollPane.ScrollBarPolicy.AS_NEEDED);
            leftScroll.setStyle("-fx-background-color: transparent; -fx-background: #f6f7fb; -fx-padding: 0; -fx-background-insets: 0;");
            leftScroll.setFocusTraversable(false);

            // 3. kart (sağ panel): işlem düğmeleri, durum, ilerleme, günlük
            Label title3 = new Label("3. Aktarım ve İşlem Günlüğü");
            title3.setFont(title1.getFont());
            title3.setStyle(title1.getStyle());
            wrap(title3);
            for (Button b : new Button[]{start, stop, sync}) fixed(b);
            start.setMaxWidth(Double.MAX_VALUE);
            stop.setMaxWidth(Double.MAX_VALUE);
            FlexRow row1 = new FlexRow(10, start, stop);
            row1.grow.add(start);
            FlexRow row2 = new FlexRow(10, sync);
            sync.setMaxWidth(Double.MAX_VALUE);
            row2.grow.add(sync);
            if (soldBtn != null) {
                fixed(soldBtn);
                soldBtn.setMaxWidth(Double.MAX_VALUE);
                row2.getChildren().add(soldBtn);
                row2.grow.add(soldBtn);
            }
            VBox actions = new VBox(8, row1, row2);
            if (soldHint != null) { wrap(soldHint); actions.getChildren().add(soldHint); }
            wrap(status);
            status.setMinHeight(Region.USE_PREF_SIZE);
            card3.getChildren().addAll(title3, actions, status, progress, log);
            card3.setSpacing(8);
            card3.setPadding(new Insets(10, 12, 12, 12));
            VBox.setVgrow(log, Priority.ALWAYS);
            log.setPrefRowCount(6);
            log.setMinHeight(100);
            card3.setMaxHeight(Double.MAX_VALUE);

            // Dış kaydırma: içerik en az görünen alan kadar uzar (günlük büyür), pencere küçükse gerçek genişlikteki
            // en küçük yüksekliğe göre taşar ve dikey çubuk görünür (fitToHeight, FlexRow'ların yatay bağımlılığını görmüyordu)
            final ScrollPane[] outerRef = new ScrollPane[1];
            HBox body = new HBox(12, leftScroll, card3) {
                @Override protected double computePrefHeight(double width) {
                    double vp = outerRef[0] == null ? 0 : outerRef[0].getViewportBounds().getHeight();
                    return Math.max(super.computeMinHeight(width), vp);
                }
            };
            body.setPadding(new Insets(10, 14, 10, 14));
            HBox.setHgrow(card3, Priority.ALWAYS);
            HBox.setHgrow(leftScroll, Priority.NEVER);
            // Çok küçük ekranda (ör. %150 ölçekli 1366x768) pencerenin tamamı kaydırılabilir; normalde kaydırma çubuğu görünmez
            ScrollPane outer = new ScrollPane(body);
            outerRef[0] = outer;
            outer.setFitToWidth(true);
            outer.setFitToHeight(false);
            outer.viewportBoundsProperty().addListener((o, a, b) -> { if (a.getHeight() != b.getHeight()) body.requestLayout(); });
            outer.setHbarPolicy(ScrollPane.ScrollBarPolicy.AS_NEEDED);
            outer.setVbarPolicy(ScrollPane.ScrollBarPolicy.AS_NEEDED);
            outer.setStyle(leftScroll.getStyle());
            outer.setFocusTraversable(false);
            root.setCenter(outer);
            if (footer != null) footer.setMinWidth(Region.USE_PREF_SIZE);

            // Sol panel genişliği pencereyle değişir (dar ekranda daha dar, geniş ekranda en çok 660)
            Runnable widths = () -> {
                double w = scene.getWidth();
                double lw = Math.max(430, Math.min(660, Math.round(w * 0.46)));
                leftScroll.setPrefWidth(lw);
                leftScroll.setMinWidth(lw);
                leftScroll.setMaxWidth(lw);
                // Yan yana yalnızca sol panelin gerçek iç genişliğine sığıyorsa (kaydırma çubuğu ve kart boşlukları düşülerek);
                // sığmazsa alt alta — böylece sol panel içeriği sağ kenarda hiçbir genişlikte kırpılmaz
                double vpw = leftScroll.getViewportBounds().getWidth();
                double inner = (vpw > 0 ? vpw : lw - 16) - left.snappedLeftInset() - left.snappedRightInset()
                    - card2.snappedLeftInset() - card2.snappedRightInset();
                double need = pageCard.prefWidth(-1) + pageType.getSpacing() + typeCard.minWidth(-1);
                boolean side = vpw > 0 && inner >= need;
                Pane want = side ? pageType : pageTypeStack;
                if (pageTypeHolder.getChildren().size() != 1 || pageTypeHolder.getChildren().get(0) != want) {
                    pageType.getChildren().clear();
                    pageTypeStack.getChildren().clear();
                    want.getChildren().addAll(pageCard, typeCard);
                    pageTypeHolder.getChildren().setAll(want);
                }
            };
            widthListener = (o, a, b) -> widths.run();
            scene.widthProperty().addListener(widthListener);
            leftScroll.viewportBoundsProperty().addListener((o, a, b) -> { if (a.getWidth() != b.getWidth()) widths.run(); });
            widths.run();

            // ---- 4) Pencere boyutu: ekranın kullanılabilir alanına göre ----
            fitStage(stage);
            NkUploaderApp.log.info("Yan panel düzeni kuruldu");
        } catch (Throwable t) {
            // Eski düzen geri kurulur (taşınan denetimler eski kaplarına döner)
            try {
                if (scene0 != null && widthListener != null) scene0.widthProperty().removeListener(widthListener);
                for (Map.Entry<Pane, List<Node>> e : saved.entrySet()) e.getKey().getChildren().setAll(e.getValue());
                for (Runnable r : undo) r.run();
                if (header != null && oldHeaderPad != null) { header.setPadding(oldHeaderPad); header.setSpacing(oldHeaderSpacing); }
                if (root != null && oldCenter != null) { root.setTop(oldTop); root.setCenter(oldCenter); }
            } catch (Throwable ignored) {
            }
            try { NkUploaderApp.log.warn("Yan panel düzeni kurulamadı, eski düzen kullanılıyor: {}", t.toString()); } catch (Throwable ignored) {}
        }
    }

    /** Düğümün yerleşim kısıtlarını ve SidePanels'in değiştirdiği alanları kaydeder; dönen Runnable eski hâlini geri kurar */
    static Runnable snapshot(Node n) {
        Map<Object, Object> props = new java.util.HashMap<>(n.getProperties());
        String style = n.getStyle();
        double[] size = n instanceof Region r ? new double[]{r.getMinWidth(), r.getPrefWidth(), r.getMaxWidth(),
            r.getMinHeight(), r.getPrefHeight(), r.getMaxHeight()} : null;
        boolean wrapText = n instanceof Labeled l && l.isWrapText();
        int rows = n instanceof TextArea ta ? ta.getPrefRowCount() : -1;
        Insets pad = n instanceof Region r ? r.getPadding() : null;
        double spacing = n instanceof VBox v ? v.getSpacing() : n instanceof HBox h ? h.getSpacing() : 0;
        return () -> {
            n.getProperties().clear();
            n.getProperties().putAll(props);
            n.setStyle(style);
            if (n instanceof Region r) {
                r.setMinWidth(size[0]); r.setPrefWidth(size[1]); r.setMaxWidth(size[2]);
                r.setMinHeight(size[3]); r.setPrefHeight(size[4]); r.setMaxHeight(size[5]);
            }
            if (n instanceof Labeled l) l.setWrapText(wrapText);
            if (n instanceof TextArea ta) ta.setPrefRowCount(rows);
            if (n instanceof Region r) r.setPadding(pad);
            if (n instanceof VBox v) v.setSpacing(spacing);
            if (n instanceof HBox h) h.setSpacing(spacing);
        };
    }

    /** Pencere ekranın kullanılabilir alanına (görev çubuğu hariç) sığdırılır; dizüstü ekranlarda alanın tamamı kullanılır */
    static void fitStage(Stage stage) {
        Rectangle2D vb = Screen.getPrimary().getVisualBounds();
        for (Screen s : Screen.getScreensForRectangle(stage.getX(), stage.getY(), Math.max(1, stage.getWidth()), Math.max(1, stage.getHeight())))
            { vb = s.getVisualBounds(); break; }
        double minW = Math.min(vb.getWidth(), 900), minH = Math.min(vb.getHeight(), 540);
        stage.setMinWidth(minW);
        stage.setMinHeight(minH);
        double w, h;
        if (vb.getWidth() < 1500 || vb.getHeight() < 860) {
            w = vb.getWidth();
            h = vb.getHeight();
        } else {
            w = Math.min(vb.getWidth(), Math.max(1366, Math.min(1680, vb.getWidth() * 0.84)));
            h = Math.min(vb.getHeight(), Math.max(800, Math.min(1000, vb.getHeight() * 0.9)));
        }
        stage.setWidth(w);
        stage.setHeight(h);
        stage.setX(vb.getMinX() + (vb.getWidth() - w) / 2);
        stage.setY(vb.getMinY() + (vb.getHeight() - h) / 2);
    }

    /**
     * Yan yana sığıyorsa tek satır (kalan genişlik "grow" denetimlerine paylaştırılır), sığmıyorsa alt alta ve tam genişlikte.
     * Düğmeler hiçbir zaman "..." ile kesilmez (çok dar pencerede, ör. %150 ölçekli küçük ekranda, alt alta dizilir).
     */
    static final class FlexRow extends Pane {
        final double gap;
        final List<Node> grow = new ArrayList<>();
        FlexRow(double gap, Node... nodes) { this.gap = gap; getChildren().addAll(nodes); }

        @Override public javafx.geometry.Orientation getContentBias() { return javafx.geometry.Orientation.HORIZONTAL; }
        double rowWidth() {
            double w = 0;
            for (Node n : getManagedChildren()) w += n.prefWidth(-1);
            return w + gap * Math.max(0, getManagedChildren().size() - 1);
        }
        boolean fits(double width) { return width < 0 || rowWidth() <= width - snappedLeftInset() - snappedRightInset() + 0.5; }
        @Override protected double computePrefWidth(double h) { return rowWidth() + snappedLeftInset() + snappedRightInset(); }
        @Override protected double computeMinWidth(double h) {
            double w = 0;
            for (Node n : getManagedChildren()) w = Math.max(w, n.minWidth(-1));
            return w + snappedLeftInset() + snappedRightInset();
        }
        @Override protected double computePrefHeight(double width) {
            double h = 0;
            List<Node> kids = getManagedChildren();
            if (fits(width)) for (Node n : kids) h = Math.max(h, n.prefHeight(-1));
            else { for (Node n : kids) h += n.prefHeight(-1); h += gap * Math.max(0, kids.size() - 1); }
            return h + snappedTopInset() + snappedBottomInset();
        }
        @Override protected double computeMinHeight(double width) { return computePrefHeight(width); }
        @Override protected void layoutChildren() {
            List<Node> kids = getManagedChildren();
            double x = snappedLeftInset(), y = snappedTopInset();
            double w = getWidth() - x - snappedRightInset();
            if (fits(getWidth())) {
                double extra = Math.max(0, w - rowWidth());
                long g = kids.stream().filter(grow::contains).count();
                double h = 0;
                for (Node n : kids) h = Math.max(h, n.prefHeight(-1));
                for (Node n : kids) {
                    double cw = n.prefWidth(-1) + (g > 0 && grow.contains(n) ? extra / g : 0);
                    n.resizeRelocate(snapPositionX(x), snapPositionY(y), snapSizeX(cw), snapSizeY(h));
                    x += cw + gap;
                }
            } else {
                for (Node n : kids) {
                    double ch = n.prefHeight(-1);
                    n.resizeRelocate(snapPositionX(x), snapPositionY(y), snapSizeX(w), snapSizeY(ch));
                    y += ch + gap;
                }
            }
        }
    }

    static Object f(Object app, String name) throws ReflectiveOperationException {
        Object v = SoldCheck.field(app, name);
        if (v == null) throw new IllegalStateException(name + " yok");
        return v;
    }

    static Parent parent(Node n) {
        Parent p = n.getParent();
        if (p == null) throw new IllegalStateException(n + " sahnede değil");
        return p;
    }

    static void need(boolean ok, String what) {
        if (!ok) throw new IllegalStateException("beklenen yapı bulunamadı: " + what);
    }

    static List<Label> labels(Pane p) {
        List<Label> r = new ArrayList<>();
        for (Node n : p.getChildren()) if (n.getClass() == Label.class) r.add((Label) n);
        return r;
    }

    /** Uzun yazı: kesilmez, satıra sarılır */
    static void wrap(Labeled l) {
        l.setWrapText(true);
        l.setMaxWidth(Double.MAX_VALUE);
        l.setMinHeight(Region.USE_PREF_SIZE);
    }

    /** Kısa yazı/düğme: hiçbir zaman daraltılıp "..." ile kesilmez */
    static void fixed(Region r) {
        r.setMinWidth(Region.USE_PREF_SIZE);
        r.setMinHeight(Region.USE_PREF_SIZE);
    }

    static void boldSmall(Label l) {
        String s = l.getStyle() == null ? "" : l.getStyle();
        if (!s.contains("-fx-font-weight")) l.setStyle(s + (s.isEmpty() || s.endsWith(";") ? "" : ";") + "-fx-font-weight: bold; -fx-text-fill: #333;");
        fixed(l);
    }
}
