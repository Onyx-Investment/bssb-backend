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
