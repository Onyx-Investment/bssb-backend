<?php

use App\Models\Lga;
use App\Models\Ward;
use App\Services\Import\SpreadsheetReader;
use App\Support\Normalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| php artisan bsguss:import-wards wards.csv
| CSV/XLSX with columns "LGA" and "Ward". Run once with the official INEC/State ward list.
*/
Artisan::command('bsguss:import-wards {file}', function (string $file) {
    $headers = array_map('strtolower', SpreadsheetReader::headers($file));
    $lgaCol = array_search('lga', $headers);
    $wardCol = array_search('ward', $headers);
    if ($lgaCol === false || $wardCol === false) {
        $this->error('The file needs "LGA" and "Ward" columns.');

        return 1;
    }
    $added = 0;
    $unknown = [];
    foreach (SpreadsheetReader::rows($file) as $row) {
        $lgaId = Normalizer::lgaId($row[$lgaCol] ?? null);
        $ward = Normalizer::name($row[$wardCol] ?? null);
        if (! $lgaId) {
            $unknown[$row[$lgaCol] ?? ''] = true;

            continue;
        }
        if ($ward && Ward::firstOrCreate(['lga_id' => $lgaId, 'name' => $ward])->wasRecentlyCreated) {
            $added++;
        }
    }
    $this->info("{$added} wards added.");
    if ($unknown) {
        $this->warn('Unknown LGAs: '.implode(', ', array_keys($unknown)));
    }

    return 0;
})->purpose('Import the ward list for the 20 Bauchi LGAs');

/* Generates a synthetic legacy register for load testing the importer. Never use real data here. */
Artisan::command('bsguss:fake-register {rows=25000} {--out=storage/app/private/fake_register.csv}', function (int $rows) {
    $faker = \Faker\Factory::create('en_NG');
    $lgas = Lga::pluck('name')->all();
    $out = fopen(base_path($this->option('out')), 'w');
    fputcsv($out, ['S/N', 'Surname', 'First Name', 'Other Names', 'Sex', 'DOB', 'LGA', 'Ward', 'Phone No', 'JAMB Reg No', 'JAMB Score', 'Exam Body', 'Exam No', 'School']);
    for ($i = 1; $i <= $rows; $i++) {
        $dob = $faker->dateTimeBetween('-21 years', '-16 years');
        fputcsv($out, [
            $i,
            strtoupper($faker->lastName()),
            $faker->firstName(),
            $faker->boolean(40) ? $faker->firstName() : '',
            $faker->randomElement(['M', 'F', 'Male', 'Female']),
            $faker->randomElement([$dob->format('d/m/Y'), $dob->format('Y-m-d'), $dob->format('d-M-Y')]),
            $faker->randomElement($lgas),
            'Ward '.$faker->numberBetween(1, 15),
            $faker->boolean(90) ? '080'.$faker->numerify('########') : '',
            $faker->boolean(95) ? '2026'.$faker->unique()->numerify('#######').strtoupper($faker->lexify('??')) : '',
            $faker->numberBetween(150, 340),
            $faker->randomElement(['WAEC', 'NECO']),
            $faker->numerify('41########'),
            strtoupper($faker->company()).' SECONDARY SCHOOL',
        ]);
    }
    fclose($out);
    $this->info("Wrote {$rows} rows to ".$this->option('out'));
})->purpose('Generate a synthetic legacy register CSV for testing');

/*
| php artisan bsguss:serve
| Development: starts the API with upload limits large enough for register files (default 64M)
| AND a queue worker for the imports, notifications and default queues. Imports are checked in
| the background, so without a worker an upload stays on "Checking rows" forever.
|   --no-worker   only the web server (run "php artisan queue:work --queue=imports,notifications,default" yourself)
*/
Artisan::command('bsguss:serve {--host=127.0.0.1} {--port=8000} {--max=64M} {--no-worker}', function () {
    $max = $this->option('max');
    $address = $this->option('host').':'.$this->option('port');
    $router = file_exists(base_path('server.php')) ? base_path('server.php') : base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');

    $worker = null;
    if (! $this->option('no-worker')) {
        if (config('queue.default') === 'sync') {
            $this->warn('QUEUE_CONNECTION=sync: imports will run inside the upload request. Use QUEUE_CONNECTION=database for large files.');
        } else {
            $worker = new \Symfony\Component\Process\Process(
                [PHP_BINARY, '-d', 'memory_limit=1G', base_path('artisan'), 'queue:work', '--queue=imports,notifications,default', '--tries=1', '--timeout=3600', '--sleep=1'],
                base_path(),
            );
            $worker->setTimeout(null)->start(fn ($type, $out) => $this->output->write('<fg=gray>[queue]</> '.$out));
            $this->info('Queue worker started (imports, notifications, default)');
        }
    }

    $this->info("BSGUSS API on http://{$address}  (upload_max_filesize={$max}, post_max_size={$max})");
    $server = new \Symfony\Component\Process\Process(
        [PHP_BINARY, '-d', "upload_max_filesize={$max}", '-d', "post_max_size={$max}", '-d', 'memory_limit=512M', '-S', $address, $router],
        public_path(),
    );
    // Stop the worker too when this command is stopped (Ctrl+C, kill, terminal closed).
    if (extension_loaded('pcntl')) {
        $this->trap([SIGINT, SIGTERM, SIGHUP], function () use ($server, $worker) {
            $worker?->stop(5);
            $server->stop(5);
        });
    }
    try {
        $server->setTimeout(null)->run(fn ($type, $out) => $this->output->write($out));
    } finally {
        $worker?->stop(5);
    }

    return $server->getExitCode();
})->purpose('Development server with upload limits for register imports, plus the queue worker');

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Artisan::command('bsguss:sync-reference', function (App\Services\InstitutionCatalogue $catalogue) {
    $r = $catalogue->sync();
    $this->info("Institutions: {$r['created']} added, {$r['updated']} updated.");
    foreach (App\Support\Settings::CATEGORIES as $key => $label) {
        $this->line(sprintf('  %-24s %d', $label, App\Models\Institution::where('category', $key)->count()));
    }
    $this->info('Wards: '.App\Services\InstitutionCatalogue::syncWards().' added. Bauchi now has '.App\Models\Ward::count().' wards.');
})->purpose('Load or refresh the national institution list and the Bauchi ward list');

/*
| php artisan bsguss:sync-fingerprints
| Loads every fingerprint already captured (tertiary enrolments and secondary screenings) into the fingerprint
| matcher (tools/fingerprint-matcher), so they can be searched: duplicate checks, "Find by fingerprint" on the
| Screening page and the disbursement desk. Run it once after starting the matcher for the first time, or after
| moving it to a new server. Safe to run again: each student's fingers are replaced, not added twice.
| Fingerprints captured while matching was off were never checked for duplicates, so matches found here are
| raised as duplicate flags (Screening → Duplicate flags) for a supervisor to review.
*/
Artisan::command('bsguss:sync-fingerprints {--no-flags : Load the fingerprints without raising duplicate flags}', function (
    App\Services\Biometrics\FingerprintMatcher $matcher,
    App\Services\DuplicateService $duplicates,
) {
    if (config('bsguss.fingerprint.driver') !== 'http' || ! $matcher->available()) {
        $this->error('The fingerprint matcher is not reachable at '.config('bsguss.fingerprint.url').'.');
        $this->line('Start it (backend/tools/fingerprint-matcher, see README.md) and set FINGERPRINT_DRIVER=http in .env, then run this again.');

        return 1;
    }
    $secondary = App\Services\SecondaryScreeningService::OFFSET;
    $loaded = 0;
    $possible = [];

    $tertiary = App\Models\BiometricEnrolment::whereHas('templates')->orderBy('enrolled_at')->orderBy('id');
    $this->info('Tertiary students: '.$tertiary->count());
    $bar = $this->output->createProgressBar($tertiary->count());
    $tertiary->with('templates')->chunkById(100, function ($rows) use ($matcher, &$loaded, &$possible, $bar) {
        foreach ($rows as $e) {
            $r = $matcher->enrolAndSearch($e->student_id, App\Services\Biometrics\EnrolmentService::gallery($e->templates->keyBy('finger')));
            if (! $r['checked']) {
                throw new RuntimeException("The matcher stopped answering at student {$e->student_id}. Nothing is lost: run the command again.");
            }
            $loaded++;
            foreach ($r['matches'] as $m) {
                $possible[] = [$e->student_id, $m['student_id'], $m['score'], $m['finger'] ?? null];
            }
            $bar->advance();
        }
    });
    $bar->finish();
    $this->newLine();

    $pupils = App\Models\SecondaryScreening::whereHas('fingerprints')->orderBy('id');
    $this->info('Secondary pupils: '.$pupils->count());
    $pupils->with('fingerprints')->chunkById(100, function ($rows) use ($matcher, $secondary, &$loaded) {
        foreach ($rows as $s) {
            $matcher->enrolAndSearch($secondary + $s->secondary_pupil_id, App\Services\Biometrics\EnrolmentService::gallery($s->fingerprints->keyBy('finger')));
            $loaded++;
        }
    });

    // Matches between tertiary students (a secondary pupil matching a tertiary student is expected: same person later).
    $possible = collect($possible)->reject(fn ($p) => App\Services\SecondaryScreeningService::isSecondarySubject((int) $p[1]))
        ->unique(fn ($p) => min($p[0], $p[1]).'-'.max($p[0], $p[1]))->values();
    $flagged = 0;
    if (! $this->option('no-flags')) {
        foreach ($possible as [$a, $b, $score, $finger]) {
            if ($duplicates->flag($a, (int) $b, 'fingerprint', $score, 'Found when loading saved fingerprints into the matcher'.($finger ? " (matched on {$finger})" : ''))?->wasRecentlyCreated) {
                $flagged++;
            }
        }
    }
    $this->info("Loaded {$loaded} people into the matcher.");
    if ($possible->isNotEmpty()) {
        $this->warn("{$possible->count()} pair(s) of students share a fingerprint".($this->option('no-flags') ? '.' : ": {$flagged} new duplicate flag(s) raised for review."));
        $this->table(['Student', 'Matches student', 'Score'], $possible->map(fn ($p) => [$p[0], $p[1], $p[2]])->all());
    }

    return 0;
})->purpose('Load all saved fingerprints into the fingerprint matcher');

/*
| php artisan bsguss:super-admin
| Sets the super admin's login from SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD in .env (or --email / --password,
| or asks for the password). db:seed only creates the super admin the first time, so changing .env later has no
| effect on an existing account: run this instead. Updates the existing super admin (or creates one), and makes sure
| the account is active.
*/
Artisan::command('bsguss:super-admin {--email= : Login email (default: SUPER_ADMIN_EMAIL)} {--password= : New password (default: SUPER_ADMIN_PASSWORD, or asked)}', function () {
    if (app()->configurationIsCached() && ! $this->option('email') && ! $this->option('password')) {
        $this->error('The configuration is cached, so .env cannot be read. Run  php artisan config:clear  and then this again.');

        return 1;
    }
    $email = strtolower(trim((string) ($this->option('email') ?: env('SUPER_ADMIN_EMAIL') ?: 'superadmin@bsguss.local')));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error("“{$email}” is not a valid email address.");

        return 1;
    }
    $password = (string) ($this->option('password') ?: env('SUPER_ADMIN_PASSWORD') ?: '');
    if ($password === '') {
        $password = (string) $this->secret('New password for '.$email);
        if ($password !== (string) $this->secret('Type it again')) {
            $this->error('The passwords do not match.');

            return 1;
        }
    }
    if (strlen($password) < 8) {
        $this->error('Use a password of at least 8 characters.');

        return 1;
    }

    $byEmail = App\Models\User::where('email', $email)->first();
    if ($byEmail && ! $byEmail->hasRole('super_admin')) {
        $this->error("{$email} already belongs to another staff account ({$byEmail->name}). Choose a different email.");

        return 1;
    }
    $user = $byEmail ?? App\Models\User::role('super_admin')->orderBy('id')->first();
    $created = ! $user;
    $user ??= new App\Models\User(['name' => 'System Administrator']);
    $old = $user->email;
    $user->fill(['email' => $email, 'password' => $password, 'type' => App\Models\User::TYPE_STAFF, 'is_active' => true])->save();
    $user->assignRole('super_admin');
    $user->tokens()->delete(); // sign out old sessions
    App\Support\Audit::log('users.super_admin_reset', $user, ['old_email' => $old, 'new_email' => $email, 'by' => 'console']);

    $this->info(($created ? 'Super admin created: ' : 'Super admin updated: ').$email.($old && $old !== $email ? " (was {$old})" : ''));
    $this->line('Log in to the admin portal with this email and the password you set.');

    return 0;
})->purpose('Set the super admin login from .env (or options)');

/*
| php artisan bsguss:fingerprint-check
| Checks fingerprint matching end to end and says what is wrong: is the matcher reachable, how many people it holds
| compared with the database, and whether saved fingerprints find their own student again (each one is searched
| with one of its own saved prints). The report is also written to storage/logs/fingerprint-check.log.
*/
Artisan::command('bsguss:fingerprint-check {--students=5 : How many enrolled students to test} {--scan : Also take a fresh scan from the reader (Mac bridge) and score it against every enrolled student} {--twice : Take two scans of the same finger and score them against each other (tests the reader and matcher alone)} {--bridge=http://127.0.0.1:15896 : The fingerprint bridge}', function () {
    $lines = [];
    $say = function (string $level, string $text) use (&$lines) {
        $lines[] = strtoupper($level).': '.$text;
        $level === 'ok' ? $this->info($text) : ($level === 'warn' ? $this->warn($text) : ($level === 'error' ? $this->error($text) : $this->line($text)));
    };
    $finish = function (int $code) use (&$lines) {
        @file_put_contents(storage_path('logs/fingerprint-check.log'), '['.now()."]\n".implode("\n", $lines)."\n");

        return $code;
    };
    $cfg = config('bsguss.fingerprint');
    $say('info', "Driver: {$cfg['driver']}, matcher: {$cfg['url']}, token: ".($cfg['token'] ? 'set' : 'not set').", match threshold: {$cfg['match_threshold']}");
    if ($cfg['driver'] !== 'http') {
        $say('error', 'FINGERPRINT_DRIVER is not "http" (check .env for a duplicate line, then php artisan config:clear).');

        return $finish(1);
    }
    $http = Illuminate\Support\Facades\Http::baseUrl($cfg['url'])->withToken((string) $cfg['token'])->acceptJson()->timeout(60);
    try {
        $health = $http->get('/health')->json();
    } catch (Throwable $e) {
        $say('error', 'The matcher is not reachable: '.$e->getMessage());

        return $finish(1);
    }
    $say('ok', "Matcher is running: {$health['subjects']} people, {$health['fingers']} fingers loaded.");

    $enrolments = App\Models\BiometricEnrolment::whereHas('templates')->with('templates', 'student.latestApplication')->orderByDesc('id')->get();
    $fingers = $enrolments->sum(fn ($e) => $e->templates->count());
    $say('info', "Database: {$enrolments->count()} students with saved fingerprints ({$fingers} fingers).");
    if ($enrolments->isEmpty()) {
        $say('warn', 'No fingerprints are saved yet: capture a student at Biometric capture first.');

        return $finish(1);
    }
    if ($health['subjects'] < $enrolments->count()) {
        $say('warn', 'The matcher holds fewer people than the database. Run: php artisan bsguss:sync-fingerprints');
    }
    $probe = $http->post('/identify', ['template' => 'png:'.base64_encode('not an image')]);
    if ($probe->status() === 401) {
        $say('error', 'The matcher refused the token: FINGERPRINT_SERVICE_TOKEN does not match ~/.bsguss-matcher/token.');

        return $finish(1);
    }

    $found = 0;
    foreach ($enrolments->take((int) $this->option('students')) as $e) {
        $s = $e->student;
        $app = $s?->latestApplication;
        $who = "Student {$e->student_id} ({$s?->full_name}; application ".($app ? "{$app->reference}, {$app->status}" : 'none').')';
        foreach ($e->templates as $t) {
            $tpl = (string) $t->template;
            $kind = str_starts_with($tpl, 'png:') ? 'image' : 'template';
            $size = '';
            if ($kind === 'image' && ($bin = base64_decode(substr($tpl, 4), true)) && strlen($bin) > 24 && substr($bin, 1, 3) === 'PNG') {
                $size = ' '.unpack('N', substr($bin, 16, 4))[1].'x'.unpack('N', substr($bin, 20, 4))[1];
            }
            $r = $http->post('/identify', ['template' => $tpl]);
            if ($r->status() === 422) {
                $say('warn', "{$who} {$t->finger}: the saved print cannot be read by the matcher ({$kind}{$size}, quality {$t->quality}). Was it captured with the training (mock) scanner?");

                continue;
            }
            $top = collect($r->json('matches') ?? [])->first();
            if ($top && (int) $top['subject_id'] === $e->student_id) {
                $found++;
                $say('ok', "{$who} {$t->finger}: finds itself, score {$top['score']} ({$kind}{$size}).");
            } else {
                $say('warn', "{$who} {$t->finger}: does not find itself (best: ".($top ? "student {$top['subject_id']}, score {$top['score']}" : 'nothing').'). Run: php artisan bsguss:sync-fingerprints');
            }
            break; // one finger per student is enough
        }
        if ($app === null || $app->status === 'draft') {
            $say('warn', "{$who}: has no submitted application, so Find by fingerprint on the Screening page will not show this student.");
        }
    }
    $say('info', "{$found} of ".min($enrolments->count(), (int) $this->option('students')).' students tested find themselves.');

    if ($this->option('twice')) {
        $dir = storage_path('app/private/fingerprint-check');
        @mkdir($dir, 0700, true);
        $scan = function (string $prompt) use ($dir) {
            $this->newLine();
            $this->line($prompt);
            $cap = Illuminate\Support\Facades\Http::timeout(40)->acceptJson()->post(rtrim($this->option('bridge'), '/').'/capture', ['timeout' => 25]);
            if (! $cap->successful() || ! $cap->json('image')) {
                throw new RuntimeException('The reader did not return a print: '.($cap->json('message') ?? $cap->body()));
            }
            $png = base64_decode($cap->json('image'));
            $name = 'twice-'.now()->format('His').'-'.Illuminate\Support\Str::random(3).'.png';
            file_put_contents("{$dir}/{$name}", $png);
            if (! function_exists('imagecreatefromstring') || ! ($img = @imagecreatefromstring($png))) {
                $this->line("  saved as {$name}");

                return 'png:'.$cap->json('image');
            }
            [$w, $h] = [imagesx($img), imagesy($img)];
            $sum = $sq = 0;
            $n = 0;
            for ($y = (int) ($h / 4); $y < 3 * $h / 4; $y += 2) {
                for ($x = (int) ($w / 4); $x < 3 * $w / 4; $x += 2) {
                    $v = imagecolorat($img, $x, $y) & 0xFF;
                    $sum += $v;
                    $sq += $v * $v;
                    $n++;
                }
            }
            $mean = $sum / $n;
            $this->line(sprintf('  saved as %s: centre brightness %.0f, contrast %.0f (a clear print is about 40 or more)', $name, $mean, sqrt(max(0, $sq / $n - $mean * $mean))));

            return 'png:'.$cap->json('image');
        };
        try {
            $a = $scan('Scan 1: place one finger flat on the reader…');
            sleep(1);
            $b = $scan('Scan 2: lift the finger and place the SAME finger again…');
        } catch (Throwable $e) {
            $say('error', $e->getMessage());

            return $finish(1);
        }
        $tmp = 999_999_999; // a scratch subject, removed straight after
        $http->post("/subjects/{$tmp}", ['templates' => ['TEST' => $a]]);
        $score = $http->post("/subjects/{$tmp}/verify", ['template' => $b])->json('score');
        $http->delete("/subjects/{$tmp}");
        $threshold = config('bsguss.fingerprint.match_threshold');
        if ($score === null) {
            $say('warn', 'The matcher could not read one of the scans. Scan again with the finger flat on the reader.');

            return $finish(1);
        }
        $say($score >= $threshold ? 'ok' : 'warn', "Two scans of the same finger score {$score} against each other (a match is {$threshold} or more).");
        if ($score < $threshold) {
            $say('info', 'The reader is not producing prints clear enough to match. Clean the reader glass, press the finger flat and a little firmer, and if the skin is dry, touch the forehead or breathe on the finger first. Then run this again.');
        }
    }

    if ($this->option('scan')) {
        // Saves the images for inspection (development only): storage/app/private/fingerprint-check/
        $dir = storage_path('app/private/fingerprint-check');
        @mkdir($dir, 0700, true);
        foreach ($enrolments as $e) {
            foreach ($e->templates as $t) {
                if (str_starts_with((string) $t->template, 'png:')) {
                    file_put_contents("{$dir}/saved-{$e->student_id}-{$t->finger}.png", base64_decode(substr((string) $t->template, 4)));
                }
            }
        }
        $this->newLine();
        $this->line('Place a finger that was captured at Biometric capture on the reader now…');
        try {
            $cap = Illuminate\Support\Facades\Http::timeout(40)->acceptJson()->post(rtrim($this->option('bridge'), '/').'/capture', ['timeout' => 25]);
        } catch (Throwable $e) {
            $say('error', 'The fingerprint bridge is not reachable at '.$this->option('bridge').': '.$e->getMessage());

            return $finish(1);
        }
        if (! $cap->successful() || ! $cap->json('image')) {
            $say('error', 'The reader did not return a print: '.($cap->json('message') ?? $cap->body()));

            return $finish(1);
        }
        $png = base64_decode($cap->json('image'));
        $name = 'probe-'.now()->format('His').'.png';
        file_put_contents("{$dir}/{$name}", $png);
        $say('info', "Fresh scan: {$cap->json('width')}x{$cap->json('height')} from {$cap->json('reader')}, saved as storage/app/private/fingerprint-check/{$name}");

        $probe = 'png:'.$cap->json('image');
        $id = $http->post('/identify', ['template' => $probe]);
        if ($id->status() === 422) {
            $say('warn', 'The matcher could not read the fresh scan.');
        } else {
            $say('info', 'Matcher search (scores of 20 and above): '.json_encode($id->json('matches')));
        }
        foreach ($enrolments as $e) {
            $score = $http->post("/subjects/{$e->student_id}/verify", ['template' => $probe])->json('score');
            $say($score >= config('bsguss.fingerprint.match_threshold') ? 'ok' : 'info', "Fresh scan against student {$e->student_id} ({$e->student?->full_name}): best score {$score} (fingers: ".$e->templates->pluck('finger')->join(', ').')');
        }
        $say('info', 'Images saved in storage/app/private/fingerprint-check/. Delete that folder when done: it holds fingerprint images.');
    }
    $say('info', 'A fresh scan of the same finger usually scores 40 or more (often 100+); below '.$cfg['match_threshold'].' it is not counted as a match. The last Find by fingerprint scores are in storage/logs/laravel.log ("Fingerprint identify").');

    return $finish(0);
})->purpose('Check that fingerprint matching works, and say why not');

/*
| php artisan bsguss:check-paystack-transfers  (scheduled every minute)
| Settles schedules being paid through Paystack without relying on the webhook or a queue worker: sends payments
| still waiting and asks Paystack how each sent transfer ended. The finance page also does this while it is open.
*/
Artisan::command('bsguss:check-paystack-transfers', function (App\Services\Banking\PaystackTransferService $transfers) {
    foreach (App\Models\PaymentSchedule::where('status', 'paying')->where('method', 'paystack')->get() as $s) {
        $r = $transfers->check($s);
        $this->line("{$s->reference}: {$r['status']}, {$r['paid']} paid, {$r['sending']} sending, {$r['waiting']} waiting, {$r['returned']} returned");
    }
})->purpose('Settle schedules being paid through Paystack');

Schedule::command('bsguss:check-paystack-transfers')->everyMinute()->withoutOverlapping();
