# BSGUSS fingerprint matcher

Compares fingerprints for the backend: the duplicate check when a student's fingerprints are captured,
**Find by fingerprint** on the Screening page, the disbursement desk's thumbprint search and 1:1 checks.

It wraps [SourceAFIS](https://sourceafis.machinezoo.com) (Apache-2.0) in the small HTTP API the backend
already speaks (`app/Services/Biometrics/HttpFingerprintMatcher.php`). It reads the fingerprint **images**
the DigitalPersona U.are.U 4500 produces (the backend stores them as `png:<base64>`), as well as ISO/IEC 19794-2
or ANSI 378 templates from other readers.

Prints are kept in memory for fast searching and saved under its data folder (SourceAFIS templates only, not
images), so they survive restarts. The images themselves stay in the backend's database, encrypted.

## On a Mac (development)

```bash
cd backend/tools/fingerprint-matcher
./install-mac.sh
```

This installs Java and Maven with Homebrew if they are missing, builds the matcher, runs it in the background
on `http://127.0.0.1:8200` (starts again at login), sets these in `backend/.env`:

```
FINGERPRINT_DRIVER=http
FINGERPRINT_SERVICE_URL=http://127.0.0.1:8200
FINGERPRINT_SERVICE_TOKEN=<generated>
```

and loads every fingerprint already captured (`php artisan bsguss:sync-fingerprints`). Restart the backend after.

- Log: `~/.bsguss-matcher/matcher.log`
- Check it: `curl http://127.0.0.1:8200/health` → `{"ok":true,"subjects":…,"fingers":…}`
- Remove: `./uninstall-mac.sh` (keeps the data) or `./uninstall-mac.sh --purge`

## On a server (Linux or Windows)

Build once (Java 17+ and Maven): `mvn -q package` → `target/fingerprint-matcher.jar`, then run it with:

```bash
MATCHER_HOST=127.0.0.1 MATCHER_PORT=8200 MATCHER_DATA=/var/lib/bsguss-matcher \
MATCHER_TOKEN=<a long random string> java -Xmx2g -jar fingerprint-matcher.jar
```

Keep it on the same machine or private network as the backend (it has no TLS of its own). Put the same token in the
backend's `FINGERPRINT_SERVICE_TOKEN`, set `FINGERPRINT_DRIVER=http`, then run `php artisan bsguss:sync-fingerprints` once.
A systemd unit can run the command above with `Restart=always`.

| Setting | Default | |
|---|---|---|
| `MATCHER_HOST` | `127.0.0.1` | address to listen on |
| `MATCHER_PORT` | `8200` | |
| `MATCHER_DATA` | `./data` | where enrolled prints are saved |
| `MATCHER_TOKEN` | none | when set, requests need `Authorization: Bearer <token>` |
| `MATCHER_DPI` | `500` | resolution of images from other sources (HID's Windows client: 500) |
| `MATCHER_LIBFPRINT_DPI` | `700` | real resolution of the U.are.U 4500 images from the Mac bridge (290 x 384; ridges ~13 px apart) |
| `MATCHER_ENHANCE` | `1` | clean up Mac bridge images before matching (light blur + CLAHE); `0` to turn off |

Memory: about 1 GB of heap is plenty for tens of thousands of students (4 fingers each). A 1:N search compares
against every enrolled finger using all CPU cores; at this scale it takes well under a second or two.

## Images from the Mac bridge

The U.are.U 4500 read through libfprint (the Mac bridge) gives pale, grainy 290 x 384 images whose ridges are about
13 pixels apart, i.e. about 700 dpi. Read as-is at 500 dpi, two scans of the same finger scored 0 against each other.
The matcher therefore reads those images at 700 dpi after a light blur and contrast equalisation (CLAHE, 8 x 8 tiles):
on real scans the same finger then scored 60–80 and different fingers stayed below 10. Images of any other size are
read unchanged at `MATCHER_DPI`.

Good prints still matter: keep the reader glass clean (lift residue with sticky tape, then a soft lint-free cloth),
press the finger flat, and moisten dry fingers (touch the forehead). `php artisan bsguss:fingerprint-check --twice`
scans one finger twice and shows the score between the two scans.

Changing these settings (or this clean-up) changes every template: run `php artisan bsguss:sync-fingerprints` afterwards
(the Mac installer does this for you).

## Scores

SourceAFIS scores: 40 ≈ 1 false match in 10,000 (the backend's `match_threshold`, `config/bsguss.php`). Results below 20
are not reported. The training (mock) scanner's random data cannot be read and is skipped.

## API

| | Request | Response |
|---|---|---|
| `POST /subjects/{id}` | `{"templates": {"L_THUMB": "png:…", …}}` | `{"matches":[{"subject_id","score","finger"}],"stored","unreadable":[]}` (searches everyone else, then saves) |
| `POST /subjects/{id}/verify` | `{"template": "png:…"}` | `{"score"}` (404 if not enrolled) |
| `POST /identify` | `{"template": "png:…"}` | `{"matches":[{"subject_id","score","finger"}]}` best first (422 if the scan cannot be read) |
| `DELETE /subjects/{id}` | | `{"ok":true}` |
| `GET /health` | | `{"ok":true,"subjects","fingers"}` (no token needed) |
