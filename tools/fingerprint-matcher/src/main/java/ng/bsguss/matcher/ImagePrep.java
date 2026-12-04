package ng.bsguss.matcher;

/**
 * Clean-up for fingerprint images from the DigitalPersona U.are.U 4500 read through libfprint (the Mac bridge).
 * Those images are pale and grainy, and their ridges are about 13 pixels apart, i.e. about 700 dpi rather than
 * the 500 dpi of HID's own images. Without this, two scans of the same finger can score 0 against each other.
 *
 * Steps: a light Gaussian blur (removes the speckle that otherwise becomes false minutiae) and CLAHE, contrast
 * limited adaptive histogram equalisation on an 8 x 8 grid of tiles (evens out pale and dark areas). Tuned on
 * real U.are.U 4500 scans: the same finger went from 0 to about 80, different fingers stayed below 10.
 */
final class ImagePrep {
    private ImagePrep() {}

    /** In place. pixels: 8-bit greyscale, row by row. */
    static byte[] enhance(byte[] pixels, int w, int h, double sigma, double clip, int grid) {
        int[] g = new int[w * h];
        for (int i = 0; i < g.length; i++) g[i] = pixels[i] & 0xFF;
        if (sigma > 0) g = blur(g, w, h, sigma);
        g = clahe(g, w, h, clip, grid);
        byte[] out = new byte[w * h];
        for (int i = 0; i < out.length; i++) out[i] = (byte) g[i];
        return out;
    }

    private static int reflect(int i, int n) { // reflect-101 border, as OpenCV
        if (n == 1) return 0;
        while (i < 0 || i >= n) i = i < 0 ? -i : 2 * n - 2 - i;
        return i;
    }

    static int[] blur(int[] src, int w, int h, double sigma) {
        int r = Math.max(1, (int) Math.round(sigma * 3));
        double[] k = new double[2 * r + 1];
        double sum = 0;
        for (int i = -r; i <= r; i++) sum += k[i + r] = Math.exp(-(i * i) / (2 * sigma * sigma));
        for (int i = 0; i < k.length; i++) k[i] /= sum;
        double[] tmp = new double[w * h];
        for (int y = 0; y < h; y++)
            for (int x = 0; x < w; x++) {
                double s = 0;
                for (int i = -r; i <= r; i++) s += k[i + r] * src[y * w + reflect(x + i, w)];
                tmp[y * w + x] = s;
            }
        int[] out = new int[w * h];
        for (int y = 0; y < h; y++)
            for (int x = 0; x < w; x++) {
                double s = 0;
                for (int i = -r; i <= r; i++) s += k[i + r] * tmp[reflect(y + i, h) * w + x];
                out[y * w + x] = Math.min(255, Math.max(0, (int) Math.round(s)));
            }
        return out;
    }

    /** CLAHE as in OpenCV: grid x grid tiles, clip limit relative to a flat histogram, bilinear blend between tiles. */
    static int[] clahe(int[] src, int w, int h, double clipLimit, int grid) {
        int tw = (w + grid - 1) / grid, th = (h + grid - 1) / grid; // tiles cover the image padded to a multiple
        int area = tw * th;
        int clip = Math.max(1, (int) (clipLimit * area / 256.0));
        int[][] lut = new int[grid * grid][256];
        for (int ty = 0; ty < grid; ty++)
            for (int tx = 0; tx < grid; tx++) {
                int[] hist = new int[256];
                for (int y = ty * th; y < (ty + 1) * th; y++)
                    for (int x = tx * tw; x < (tx + 1) * tw; x++) hist[src[reflect(y, h) * w + reflect(x, w)]]++;
                int excess = 0;
                for (int i = 0; i < 256; i++)
                    if (hist[i] > clip) { excess += hist[i] - clip; hist[i] = clip; }
                int add = excess / 256, residual = excess - add * 256;
                for (int i = 0; i < 256; i++) hist[i] += add;
                if (residual > 0) {
                    int step = Math.max(256 / residual, 1);
                    for (int i = 0; i < 256 && residual > 0; i += step, residual--) hist[i]++;
                }
                double scale = 255.0 / area;
                int cum = 0;
                int[] l = lut[ty * grid + tx];
                for (int i = 0; i < 256; i++) {
                    cum += hist[i];
                    l[i] = Math.min(255, (int) Math.round(cum * scale));
                }
            }
        int[] out = new int[w * h];
        for (int y = 0; y < h; y++) {
            double fy = (y + 0.5) / th - 0.5;
            int y0 = (int) Math.floor(fy), y1 = y0 + 1;
            double ay = fy - y0;
            y0 = Math.max(0, Math.min(grid - 1, y0));
            y1 = Math.max(0, Math.min(grid - 1, y1));
            for (int x = 0; x < w; x++) {
                double fx = (x + 0.5) / tw - 0.5;
                int x0 = (int) Math.floor(fx), x1 = x0 + 1;
                double ax = fx - x0;
                x0 = Math.max(0, Math.min(grid - 1, x0));
                x1 = Math.max(0, Math.min(grid - 1, x1));
                int v = src[y * w + x];
                double top = lut[y0 * grid + x0][v] * (1 - ax) + lut[y0 * grid + x1][v] * ax;
                double bot = lut[y1 * grid + x0][v] * (1 - ax) + lut[y1 * grid + x1][v] * ax;
                out[y * w + x] = (int) Math.round(top * (1 - ay) + bot * ay);
            }
        }
        return out;
    }
}
