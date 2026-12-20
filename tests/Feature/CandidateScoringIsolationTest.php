<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The candidate scoring work must stay out of the request path until the
 * product owner approves it.
 *
 * GroupRppCalculator and MatchupAdvantageCandidate exist so the proposed
 * numbers can be reviewed. If either is ever wired into a controller, a route
 * or the live calculator by accident, an unapproved scoring rule starts
 * reaching coaches. This test fails the moment that happens, so the wiring has
 * to be a deliberate act with this test updated alongside it.
 */
class CandidateScoringIsolationTest extends TestCase
{
    private const CANDIDATES = [
        'GroupRppCalculator',
        'MatchupAdvantageCandidate',
    ];

    /** Directories that make up the live request path. */
    private const REQUEST_PATH = [
        'app/Http',
        'app/Services/PlayRppScoreCalculator.php',
        'app/Support',
        'routes',
    ];

    public function test_no_candidate_scoring_class_is_reachable_from_the_request_path(): void
    {
        $base = base_path();
        $offenders = [];

        foreach (self::REQUEST_PATH as $target) {
            foreach ($this->phpFilesIn($base.'/'.$target) as $file) {
                $contents = (string) file_get_contents($file);

                foreach (self::CANDIDATES as $candidate) {
                    if (str_contains($contents, $candidate)) {
                        $offenders[] = str_replace($base.'/', '', $file).' references '.$candidate;
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Candidate scoring logic has been wired into the live request path:\n  ".implode("\n  ", $offenders)
        );
    }

    public function test_the_candidate_classes_do_exist_so_this_test_is_not_vacuous(): void
    {
        $this->assertTrue(class_exists(\App\Services\GroupRppCalculator::class));
        $this->assertTrue(class_exists(\App\Services\MatchupAdvantageCandidate::class));
    }

    /** @return array<int,string> */
    private function phpFilesIn(string $path): array
    {
        if (is_file($path)) {
            return str_ends_with($path, '.php') ? [$path] : [];
        }

        if (! is_dir($path)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
