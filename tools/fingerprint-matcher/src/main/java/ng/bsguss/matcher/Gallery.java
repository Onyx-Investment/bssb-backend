package ng.bsguss.matcher;

import com.machinezoo.sourceafis.FingerprintCompatibility;
import com.machinezoo.sourceafis.FingerprintImage;
import com.machinezoo.sourceafis.FingerprintImageOptions;
import com.machinezoo.sourceafis.FingerprintMatcher;
import com.machinezoo.sourceafis.FingerprintTemplate;

import java.awt.image.BufferedImage;
import java.io.ByteArrayInputStream;
import java.io.ByteArrayOutputStream;
import java.io.DataInputStream;
import java.io.DataOutputStream;
import java.io.IOException;
import java.nio.file.DirectoryStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.util.ArrayList;
import java.util.Base64;
import java.util.Comparator;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import javax.imageio.ImageIO;

/**
 * Everyone enrolled: subject id -> finger -> SourceAFIS template. Kept in memory for fast 1:N search and saved
 * on disk (one small file per subject, written atomically) so it survives restarts.
 */
final class Gallery {
    private final Path dir;
    private final double dpi;
    /** Real resolution of libfprint's U.are.U 4500 images (ridges ~13 px apart), and whether to clean them up. */
    private final double libfprintDpi = Double.parseDouble(System.getenv().getOrDefault("MATCHER_LIBFPRINT_DPI", "700"));
    private final boolean enhanceLibfprint = !"0".equals(System.getenv().getOrDefault("MATCHER_ENHANCE", "1"));
    private final Map<Long, Map<String, FingerprintTemplate>> subjects = new ConcurrentHashMap<>();

    Gallery(Path dir, double dpi) throws IOException {
        this.dir = dir;
        this.dpi = dpi;
        Files.createDirectories(dir);
        load();
    }

    int size() { return subjects.size(); }

    int fingers() { return subjects.values().stream().mapToInt(Map::size).sum(); }

    /**
     * Turns what the backend sends into a template:
     *  - "png:<base64>" (or "image:<base64>"): a fingerprint image from a DigitalPersona reader (PNG, BMP or JPEG);
     *  - otherwise base64 of an ISO/IEC 19794-2 or ANSI 378 template (e.g. SecuGen), or a SourceAFIS template.
     */
    FingerprintTemplate template(String encoded) {
        if (encoded == null || encoded.isBlank()) throw new IllegalArgumentException("Empty template");
        String s = encoded.trim();
        int colon = s.indexOf(':');
        if (colon > 0 && colon < 12) {
            String kind = s.substring(0, colon).toLowerCase();
            byte[] bytes = decode(s.substring(colon + 1));
            if (kind.equals("png") || kind.equals("image") || kind.equals("bmp") || kind.equals("jpeg")) {
                return fromImage(bytes);
            }
            throw new IllegalArgumentException("Unknown template kind: " + kind);
        }
        byte[] bytes = decode(s);
        try {
            return FingerprintCompatibility.importTemplate(bytes); // ISO 19794-2, ANSI 378
        } catch (RuntimeException notStandard) {
            try {
                return new FingerprintTemplate(bytes); // a SourceAFIS template
            } catch (RuntimeException e) {
                // A raw image sent without the "png:" prefix
                return fromImage(bytes);
            }
        }
    }

    /** Sizes of the U.are.U 4500 images libfprint returns (the Mac bridge turns them upright: 290 x 384). */
    private static boolean libfprintUru(int w, int h) { return (w == 290 && h == 384) || (w == 384 && h == 290); }

    /**
     * A fingerprint image to a template. Images from the Mac bridge (libfprint) are cleaned up and read at their
     * real resolution (see ImagePrep); any other image (e.g. HID's Windows client) at the configured dpi.
     */
    FingerprintTemplate fromImage(byte[] bytes) {
        BufferedImage img;
        try {
            img = ImageIO.read(new ByteArrayInputStream(bytes));
        } catch (IOException e) {
            img = null;
        }
        if (img == null) throw new IllegalArgumentException("Unsupported image format");
        int w = img.getWidth(), h = img.getHeight();
        byte[] grey = new byte[w * h];
        boolean plainGrey = img.getType() == BufferedImage.TYPE_BYTE_GRAY || (img.getRaster().getNumBands() == 1 && img.getColorModel().getPixelSize() <= 8);
        for (int y = 0; y < h; y++)
            for (int x = 0; x < w; x++) {
                if (plainGrey) {
                    // The stored grey values as they are: getRGB() would apply a gamma curve and shift them by ~30 levels.
                    grey[y * w + x] = (byte) img.getRaster().getSample(x, y, 0);
                } else {
                    int rgb = img.getRGB(x, y);
                    int r = (rgb >> 16) & 0xFF, g = (rgb >> 8) & 0xFF, b = rgb & 0xFF;
                    grey[y * w + x] = (byte) Math.round(0.299 * r + 0.587 * g + 0.114 * b);
                }
            }
        if (libfprintUru(w, h) && enhanceLibfprint) {
            byte[] clean = ImagePrep.enhance(grey, w, h, 1.2, 3.0, 8);
            return new FingerprintTemplate(new FingerprintImage(w, h, clean, new FingerprintImageOptions().dpi(libfprintDpi)));
        }
        return new FingerprintTemplate(new FingerprintImage(w, h, grey, new FingerprintImageOptions().dpi(dpi)));
    }

    private static byte[] decode(String b64) {
        String clean = b64.contains(",") && b64.startsWith("data:") ? b64.substring(b64.indexOf(',') + 1) : b64;
        return Base64.getMimeDecoder().decode(clean);
    }

    /** Replaces a subject's fingers (enrolment or re-enrolment). */
    void put(long id, Map<String, FingerprintTemplate> fingers) throws IOException {
        Map<String, FingerprintTemplate> copy = new LinkedHashMap<>(fingers);
        save(id, copy);
        subjects.put(id, copy);
    }

    void remove(long id) throws IOException {
        subjects.remove(id);
        Files.deleteIfExists(file(id));
    }

    Map<String, FingerprintTemplate> get(long id) { return subjects.get(id); }

    /** A match: who, how close (SourceAFIS score; 40 is about a 0.01% false match rate) and on which finger. */
    record Hit(long subject, double score, String finger) {}

    /**
     * 1:N search of one probe against every enrolled finger (except {@code skip}). Best score per subject,
     * best first, down to {@code floor}, at most {@code limit}.
     */
    List<Hit> search(FingerprintTemplate probe, long skip, double floor, int limit) {
        FingerprintMatcher matcher = new FingerprintMatcher(probe);
        List<Hit> hits = subjects.entrySet().parallelStream()
            .filter(e -> e.getKey() != skip)
            .map(e -> {
                Hit best = null;
                for (Map.Entry<String, FingerprintTemplate> f : e.getValue().entrySet()) {
                    double score = matcher.match(f.getValue());
                    if (best == null || score > best.score()) best = new Hit(e.getKey(), score, f.getKey());
                }
                return best;
            })
            .filter(h -> h != null && h.score() >= floor)
            .sorted(Comparator.comparingDouble(Hit::score).reversed())
            .limit(limit)
            .toList();
        return new ArrayList<>(hits);
    }

    /** 1:1: the best score of the probe against this subject's fingers, or -1 when the subject is not enrolled. */
    double verify(long id, FingerprintTemplate probe) {
        Map<String, FingerprintTemplate> fingers = subjects.get(id);
        if (fingers == null || fingers.isEmpty()) return -1;
        FingerprintMatcher matcher = new FingerprintMatcher(probe);
        double best = 0;
        for (FingerprintTemplate t : fingers.values()) best = Math.max(best, matcher.match(t));
        return best;
    }

    // --- storage: <dir>/<id>.fp = count, then for each finger: name (UTF), length, SourceAFIS template bytes

    private Path file(long id) { return dir.resolve(id + ".fp"); }

    private void save(long id, Map<String, FingerprintTemplate> fingers) throws IOException {
        ByteArrayOutputStream buf = new ByteArrayOutputStream();
        try (DataOutputStream out = new DataOutputStream(buf)) {
            out.writeInt(fingers.size());
            for (Map.Entry<String, FingerprintTemplate> e : fingers.entrySet()) {
                byte[] t = e.getValue().toByteArray();
                out.writeUTF(e.getKey());
                out.writeInt(t.length);
                out.write(t);
            }
        }
        Path tmp = dir.resolve(id + ".fp.tmp");
        Files.write(tmp, buf.toByteArray());
        Files.move(tmp, file(id), StandardCopyOption.REPLACE_EXISTING, StandardCopyOption.ATOMIC_MOVE);
    }

    private void load() throws IOException {
        int bad = 0;
        try (DirectoryStream<Path> files = Files.newDirectoryStream(dir, "*.fp")) {
            for (Path p : files) {
                String name = p.getFileName().toString();
                try (DataInputStream in = new DataInputStream(Files.newInputStream(p))) {
                    long id = Long.parseLong(name.substring(0, name.length() - 3));
                    int n = in.readInt();
                    Map<String, FingerprintTemplate> fingers = new LinkedHashMap<>();
                    for (int k = 0; k < n; k++) {
                        String finger = in.readUTF();
                        byte[] t = in.readNBytes(in.readInt());
                        fingers.put(finger, new FingerprintTemplate(t));
                    }
                    subjects.put(id, fingers);
                } catch (RuntimeException | IOException e) {
                    bad++;
                    System.err.println("Skipping unreadable gallery file " + name + ": " + e.getMessage());
                }
            }
        }
        System.out.println("Gallery loaded: " + subjects.size() + " subjects, " + fingers() + " fingers" + (bad > 0 ? ", " + bad + " unreadable" : "") + " from " + dir);
    }

}
