<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/WorkRepository.php';

foreach ([
    ['2026-01-31',1,'2026-02-28'],
    ['2028-01-31',1,'2028-02-29'],
    ['2028-02-29',12,'2029-02-28'],
    ['2026-12-31',2,'2027-02-28'],
    ['2026-12-16',1,'2027-01-16'],
] as [$completed,$months,$expected]) {
    $actual = WorkRepository::nextDue($completed,$months);
    if ($actual !== $expected) throw new RuntimeException("Expected $expected for $completed + $months months, got $actual.");
}
echo "Inspection calendar tests passed.\n";
