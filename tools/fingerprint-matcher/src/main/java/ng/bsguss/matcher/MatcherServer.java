package ng.bsguss.matcher;

import com.machinezoo.sourceafis.FingerprintTemplate;
import com.sun.net.httpserver.HttpExchange;
import com.sun.net.httpserver.HttpServer;

import java.io.IOException;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.security.MessageDigest;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.Executors;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * The fingerprint matcher the BSGUSS backend talks to (FINGERPRINT_DRIVER=http). Contract, as in
 * app/Services/Biometrics/HttpFingerprintMatcher.php:
 *
 *   POST   /subjects/{id}         {templates: {finger: template}} -> {matches: [{subject_id, score, finger}]}
 *   POST   /subjects/{id}/verify  {template}                      -> {score}
 *   POST   /identify              {template}                      -> {matches: [{subject_id, score, finger}]}  best first
 *   POST   /compare               {a, b}                          -> {score}   two scans, e.g. one finger scanned twice
 *   DELETE /subjects/{id}                                          -> {ok: true}
 *
 * A finger scanned twice comes as two entries ("L_THUMB" and "L_THUMB#2"); results name the finger without "#2".
 *   GET    /health                                                 -> {ok: true, subjects, fingers}
 *
 * Settings (environment): MATCHER_HOST (127.0.0.1), MATCHER_PORT (8200), MATCHER_DATA (./data),
 * MATCHER_TOKEN (optional: requires "Authorization: Bearer <token>"), MATCHER_DPI (500: DigitalPersona U.are.U).
 */
public final class MatcherServer {
    private static final Pattern SUBJECT = Pattern.compile("^/subjects/(\\d+)(/verify)?/?$");
    /** Matches below this are not worth reporting; the backend applies its own threshold (40). */
    private static final double REPORT_FLOOR = 20;
    private static final int MAX_BODY = 20 * 1024 * 1024;

    private final Gallery gallery;
    private final String token;

    private MatcherServer(Gallery gallery, String token) {
        this.gallery = gallery;
        this.token = token == null || token.isBlank() ? null : token.trim();
    }

    public static void main(String[] args) throws Exception {
        String host = env("MATCHER_HOST", "127.0.0.1");
        int port = Integer.parseInt(env("MATCHER_PORT", "8200"));
        Path data = Path.of(env("MATCHER_DATA", "data")).toAbsolutePath();
        double dpi = Double.parseDouble(env("MATCHER_DPI", "500"));
        MatcherServer app = new MatcherServer(new Gallery(data, dpi), System.getenv("MATCHER_TOKEN"));

        HttpServer server = HttpServer.create(new InetSocketAddress(host, port), 64);
        server.createContext("/", app::handle);
        server.setExecutor(Executors.newFixedThreadPool(Math.max(4, Runtime.getRuntime().availableProcessors())));
        server.start();
        System.out.println("BSGUSS fingerprint matcher listening on http://" + host + ":" + port + (app.token != null ? " (token required)" : ""));
    }

    private static String env(String k, String fallback) {
        String v = System.getenv(k);
        return v == null || v.isBlank() ? fallback : v.trim();
    }

    private void handle(HttpExchange x) throws IOException {
        long started = System.nanoTime();
        String method = x.getRequestMethod();
        String path = x.getRequestURI().getPath();
        int status = 500;
        try {
            if (method.equals("GET") && path.equals("/health")) {
                status = send(x, 200, Map.of("ok", true, "subjects", gallery.size(), "fingers", gallery.fingers()));
                return;
            }
            if (!authorised(x)) {
                status = send(x, 401, Map.of("error", "unauthorised"));
                return;
            }
            Matcher m = SUBJECT.matcher(path);
            if (method.equals("POST") && path.equals("/identify")) {
                status = identify(x);
            } else if (method.equals("POST") && path.equals("/compare")) {
                status = compare(x);
            } else if (m.matches() && method.equals("POST") && m.group(2) != null) {
                status = verify(x, Long.parseLong(m.group(1)));
            } else if (m.matches() && method.equals("POST")) {
                status = enrol(x, Long.parseLong(m.group(1)));
            } else if (m.matches() && method.equals("DELETE") && m.group(2) == null) {
                gallery.remove(Long.parseLong(m.group(1)));
                status = send(x, 200, Map.of("ok", true));
            } else {
                status = send(x, 404, Map.of("error", "not_found"));
            }
        } catch (IllegalArgumentException e) {
            status = send(x, 422, Map.of("error", "bad_request", "message", String.valueOf(e.getMessage())));
        } catch (Exception e) {
            e.printStackTrace();
            status = send(x, 500, Map.of("error", "server_error", "message", String.valueOf(e.getMessage())));
        } finally {
            System.out.printf("%s %s -> %d (%d ms)%n", method, path, status, (System.nanoTime() - started) / 1_000_000);
        }
    }

    /** Stores the subject's fingers and searches everyone else with each of them (duplicate check). */
    private int enrol(HttpExchange x, long id) throws IOException {
        Map<String, Object> body = body(x);
        Object raw = body.get("templates");
        if (!(raw instanceof Map<?, ?> given) || given.isEmpty()) throw new IllegalArgumentException("templates: give at least one finger");
        Map<String, FingerprintTemplate> fingers = new LinkedHashMap<>();
        List<Object> unreadable = new ArrayList<>();
        for (Map.Entry<?, ?> e : given.entrySet()) {
            String finger = String.valueOf(e.getKey());
            try {
                fingers.put(finger, gallery.template(String.valueOf(e.getValue())));
            } catch (RuntimeException bad) {
                unreadable.add(finger); // e.g. the training (mock) scanner's random data
            }
        }
        // Search with each finger before saving, so the subject never matches itself.
        Map<Long, Gallery.Hit> best = new LinkedHashMap<>();
        for (Map.Entry<String, FingerprintTemplate> f : fingers.entrySet()) {
            for (Gallery.Hit h : gallery.search(f.getValue(), id, REPORT_FLOOR, 20)) {
                Gallery.Hit cur = best.get(h.subject());
                if (cur == null || h.score() > cur.score()) best.put(h.subject(), new Gallery.Hit(h.subject(), h.score(), finger(f.getKey())));
            }
        }
        if (fingers.isEmpty()) gallery.remove(id);
        else gallery.put(id, fingers);

        List<Object> matches = new ArrayList<>();
        best.values().stream().sorted((a, b) -> Double.compare(b.score(), a.score()))
            .forEach(h -> matches.add(Map.of("subject_id", h.subject(), "score", round(h.score()), "finger", finger(h.finger()))));
        return send(x, 200, Map.of("matches", matches, "stored", fingers.size(), "unreadable", unreadable));
    }

    private int verify(HttpExchange x, long id) throws IOException {
        FingerprintTemplate probe = gallery.template(string(body(x), "template"));
        double score = gallery.verify(id, probe);
        if (score < 0) return send(x, 404, Map.of("error", "not_enrolled"));
        return send(x, 200, Map.of("score", round(score)));
    }

    private int identify(HttpExchange x) throws IOException {
        FingerprintTemplate probe = gallery.template(string(body(x), "template"));
        List<Object> matches = new ArrayList<>();
        for (Gallery.Hit h : gallery.search(probe, Long.MIN_VALUE, REPORT_FLOOR, 10)) {
            matches.add(Map.of("subject_id", h.subject(), "score", round(h.score()), "finger", finger(h.finger())));
        }
        return send(x, 200, Map.of("matches", matches));
    }

    private int compare(HttpExchange x) throws IOException {
        Map<String, Object> body = body(x);
        FingerprintTemplate a = gallery.template(string(body, "a"));
        FingerprintTemplate b = gallery.template(string(body, "b"));
        double score = Math.max(new com.machinezoo.sourceafis.FingerprintMatcher(a).match(b), new com.machinezoo.sourceafis.FingerprintMatcher(b).match(a));
        return send(x, 200, Map.of("score", round(score)));
    }

    /** "L_THUMB#2" (second scan of the left thumb) is reported as "L_THUMB". */
    private static String finger(String key) {
        int hash = key.indexOf('#');
        return hash < 0 ? key : key.substring(0, hash);
    }

    private static double round(double v) { return Math.round(v * 10) / 10.0; }

    private boolean authorised(HttpExchange x) {
        if (token == null) return true;
        String h = x.getRequestHeaders().getFirst("Authorization");
        if (h == null || !h.startsWith("Bearer ")) return false;
        return MessageDigest.isEqual(h.substring(7).trim().getBytes(StandardCharsets.UTF_8), token.getBytes(StandardCharsets.UTF_8));
    }

    @SuppressWarnings("unchecked")
    private static Map<String, Object> body(HttpExchange x) throws IOException {
        byte[] bytes = x.getRequestBody().readNBytes(MAX_BODY + 1);
        if (bytes.length > MAX_BODY) throw new IllegalArgumentException("Request too large");
        Object v = Json.parse(new String(bytes, StandardCharsets.UTF_8));
        if (!(v instanceof Map)) throw new IllegalArgumentException("Send a JSON object");
        return (Map<String, Object>) v;
    }

    private static String string(Map<String, Object> body, String key) {
        Object v = body.get(key);
        if (!(v instanceof String s) || s.isBlank()) throw new IllegalArgumentException(key + " is required");
        return s;
    }

    private static int send(HttpExchange x, int status, Object payload) throws IOException {
        byte[] out = Json.write(payload).getBytes(StandardCharsets.UTF_8);
        x.getResponseHeaders().set("Content-Type", "application/json");
        x.sendResponseHeaders(status, out.length);
        try (OutputStream o = x.getResponseBody()) {
            o.write(out);
        }
        return status;
    }
}
