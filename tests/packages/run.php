<?php

// run.php BASE [N]: asks a server that serves the package suite's app for
// every package's route, N users at once, then for all of them mixed, and
// for the pages the packages bring. Each answer must be the asked user's, and
// Telescope must have recorded each request once.
// Prints a line for each package and ends with status 1 when one failed.

declare(strict_types=1);

$base = rtrim($argv[1] ?? '', '/');
$n = (int) ($argv[2] ?? 32);

/**
 * @param list<string> $paths
 * @return list<array{0: int, 1: string}> status and body of each, in order
 */
function ask(string $base, array $paths, int $atOnce): array
{
    $answers = [];
    foreach (array_chunk($paths, $atOnce, true) as $chunk) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($chunk as $i => $path) {
            $handles[$i] = curl_init($base . $path);
            curl_setopt_array($handles[$i], [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        foreach ($handles as $i => $handle) {
            $answers[$i] = [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($handle)];
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
    }
    return $answers;
}

/** What is wrong with the answer to /pk/{name}/{id}, or null. */
function wrong(array $answer, int $id): ?string
{
    [$status, $body] = $answer;
    if ($status !== 200) {
        $said = json_decode($body, true)['message'] ?? strip_tags(substr($body, 0, 300));
        return "status {$status}: " . trim((string) preg_replace('/\s+/', ' ', (string) $said));
    }
    $got = json_decode($body, true)['id'] ?? null;
    return $got == $id ? null : "user {$id} got " . json_encode($got);
}

$names = json_decode(ask($base, ['/pk'], 1)[0][1], true);
if (!is_array($names)) {
    fwrite(STDERR, "no answer from {$base}/pk\n");
    exit(2);
}
$recorded = static fn (): int => (int) (json_decode(ask($base, ['/pk-recorded'], 1)[0][1], true)['requests'] ?? -1);
$before = $recorded();
$asked = 0;
$failed = 0;
$report = static function (string $what, int $asked, array $errors) use (&$failed): void {
    $failed += count($errors);
    printf("%-16s %4d/%-4d %s\n", $what, $asked - count($errors), $asked, $errors[0] ?? '');
};

foreach ($names as $name) {
    $errors = [];
    foreach (ask($base, array_map(static fn (int $id): string => "/pk/{$name}/{$id}", range(1, $n)), $n) as $i => $answer) {
        $errors[] = wrong($answer, $i + 1);
    }
    $report($name, $n, array_values(array_filter($errors)));
    $asked += $n;
}

// Every package in turn on the same apps: what one left behind meets the next.
mt_srand(1);
$mixed = [];
foreach ($names as $name) {
    foreach (range(1, $n) as $id) {
        $mixed[] = [$name, $id];
    }
}
shuffle($mixed);
$errors = [];
foreach (ask($base, array_map(static fn (array $m): string => "/pk/{$m[0]}/{$m[1]}", $mixed), 16) as $i => $answer) {
    $error = wrong($answer, $mixed[$i][1]);
    $errors[] = $error === null ? null : "{$mixed[$i][0]}: {$error}";
}
$report('all mixed', count($mixed), array_values(array_filter($errors)));
$asked += count($mixed);

// Telescope follows the requests of an app that lives on by Laravel Octane's events, which the
// runtime fires: it has recorded each of these requests, once.
$now = $recorded() - $before;
$report('telescope', $asked, $now === $asked ? [] : ["recorded {$now} of the {$asked} requests"]);

$pages = ['/', '/login', '/telescope', '/horizon', '/pulse', '/log-viewer', '/admin/login', '/pk-folio/7'];
foreach ($pages as $page) {
    $errors = [];
    foreach (ask($base, array_fill(0, 8, $page), 8) as $answer) {
        $errors[] = $answer[0] === 200 ? null : "status {$answer[0]}";
    }
    $report($page, 8, array_values(array_filter($errors)));
}
exit($failed === 0 ? 0 : 1);
