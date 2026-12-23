<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

// Fails when the statement coverage of a Clover report (vendor/bin/phpunit --coverage-clover) is below a minimum.
//   php tools/coverage-check.php build/clover.xml 80
[$file, $min] = [$argv[1] ?? '', (float)($argv[2] ?? 80)];
$xml = is_file($file) ? simplexml_load_file($file) : false;
$metrics = $xml !== false ? $xml->project->metrics : null;
if ($metrics === null) {
    fwrite(STDERR, "Rapporto di copertura non leggibile: $file\n");
    exit(2);
}
$total = (int)$metrics['statements'];
$covered = (int)$metrics['coveredstatements'];
$percent = $total > 0 ? 100 * $covered / $total : 0.0;
printf("Copertura delle istruzioni: %.2f%% (%d su %d), minimo %.0f%%\n", $percent, $covered, $total, $min);
exit($percent + 1e-9 < $min ? 1 : 0);
