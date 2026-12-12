import com.netarti.nkapp.utility.WmLogo;
import com.netarti.nkapp.utility.WmTile;
import java.awt.image.BufferedImage;
import java.io.File;
import javax.imageio.IIOImage;
import javax.imageio.ImageIO;
import javax.imageio.ImageWriteParam;
import javax.imageio.ImageWriter;
import javax.imageio.stream.ImageOutputStream;

/**
 * Sunucuda görsel temizliği için küçük komut satırı aracı: uygulamanın (kitapaktar, eski adı kitapekapp) temizleyicisini çalıştırır.
 * Ağ ya da yapay zekâ yok. Yalnızca güvenilir eşleşme varsa çıktı yazar (alttaki logo → WmLogo, çapraz desen → WmTile);
 * WmAlign'in koşulsuz yolu kullanılmaz. Çıktı JPEG (kalite 0,92): PNG kaynağın ~10 katı yer kaplıyordu.
 */
public final class WatermarkCli {
    /**
     * İki argüman (giriş çıkış): tek görsel, eskisi gibi (hata → istisna, sıfırdan farklı çıkış kodu).
     * Daha çok çift (giriş1 çıkış1 giriş2 çıkış2 …): hepsi TEK JVM'de işlenir — sunucuda her fotoğraf için ayrı Java
     * başlatmak (0,5 işlemcide görsel başına saniyeler) aktarımı yavaşlatıyordu. Her çift için "WMR <sıra> <json>" satırı
     * yazılır (sıra etiketi: JVM'in stdout'a yazabileceği uyarılar sonuçları kaydırmasın); bir görseldeki hata yalnızca
     * o satırı {"status":"error"} yapar.
     */
    public static void main(String[] args) throws Exception {
        if (args.length < 2 || args.length % 2 != 0) throw new IllegalArgumentException("input output required");
        ImageIO.setUseCache(false);
        if (args.length == 2) {
            System.out.println(cleanOne(args[0], args[1]));
            return;
        }
        for (int i = 0; i < args.length; i += 2) {
            String line;
            try {
                line = cleanOne(args[i], args[i + 1]);
            } catch (Throwable e) {
                line = "{\"status\":\"error\"}";
            }
            System.out.println("WMR " + (i / 2) + " " + line);
            System.out.flush();
        }
    }

    static String cleanOne(String inPath, String outPath) throws Exception {
        BufferedImage input = ImageIO.read(new File(inPath));
        if (input == null || (long) input.getWidth() * input.getHeight() > 2000000)
            throw new IllegalArgumentException("unsupported image");
        BufferedImage output = WmLogo.clean(input);
        String kind = "logo";
        if (output == input) {
            output = WmTile.clean(input);
            kind = "diagonal";
        }
        if (output == null || output == input) {
            return "{\"status\":\"skipped\",\"reason\":\"no_confident_match\"}";
        }
        BufferedImage rgb = output;
        if (output.getType() != BufferedImage.TYPE_INT_RGB) {
            rgb = new BufferedImage(output.getWidth(), output.getHeight(), BufferedImage.TYPE_INT_RGB);
            rgb.getGraphics().drawImage(output, 0, 0, null);
        }
        ImageWriter w = ImageIO.getImageWritersByFormatName("jpeg").next();
        ImageWriteParam p = w.getDefaultWriteParam();
        p.setCompressionMode(ImageWriteParam.MODE_EXPLICIT);
        p.setCompressionQuality(0.92f);
        File out = new File(outPath);
        try (ImageOutputStream os = ImageIO.createImageOutputStream(out)) {
            w.setOutput(os);
            w.write(null, new IIOImage(rgb, null, null), p);
        } finally {
            w.dispose();
        }
        return "{\"status\":\"ready\",\"kind\":\"" + kind + "\"}";
    }
}
