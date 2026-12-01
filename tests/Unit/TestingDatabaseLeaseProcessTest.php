<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestingDatabaseLease;

require_once dirname(__DIR__).'/Support/TestingDatabaseLease.php';

class TestingDatabaseLeaseProcessTest extends TestCase
{
    private string $root;

    private string $worker;

    private string $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
        $this->worker = $this->root.'/tests/Support/testing-db-lease-worker.php';
        $this->runner = $this->root.'/tests/Support/run-with-testing-db-lease.php';
    }

    public function test_first_process_blocks_second_then_release_allows_next_owner(): void
    {
        $base = $this->temporaryDirectory('lease-process-');
        $identity = hash('sha256', 'process-exclusive');
        $holder = $this->startProcess([PHP_BINARY, $this->worker, 'hold', $identity, $base, 'holder']);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));

            $blocked = $this->runProcess([PHP_BINARY, $this->worker, 'try', $identity, $base, 'blocked']);
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $blocked['exit_code']);
            $this->assertStringContainsString('LEASE_BUSY', $blocked['stderr']);

            fwrite($holder['pipes'][0], "RELEASE\n");
            fflush($holder['pipes'][0]);
            $this->assertSame('RELEASED', $this->readLine($holder['pipes'][1]));
            $this->assertSame(0, $this->finishProcess($holder)['exit_code']);
            $holder = null;

            $after = $this->runProcess([PHP_BINARY, $this->worker, 'try', $identity, $base, 'after']);
            $this->assertSame(0, $after['exit_code']);
            $this->assertStringContainsString('ACQUIRED', $after['stdout']);
        } finally {
            $this->terminateProcess($holder);
            $this->removeDirectory($base);
        }
    }

    public function test_two_real_git_worktrees_contend_on_the_same_default_machine_lock(): void
    {
        $fixture = $this->createGitWorktreeFixture();
        $databaseIdentifier = 'fixture-db-'.bin2hex(random_bytes(6));
        $identity = TestingDatabaseLease::identityForProject(
            $fixture['repository'],
            $databaseIdentifier,
        );
        $lockPath = TestingDatabaseLease::lockPathForIdentity($identity);
        $holder = $this->startProcess([
            PHP_BINARY,
            $this->worker,
            'project-hold',
            $fixture['repository'],
            $databaseIdentifier,
            'fixture-holder',
        ]);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));
            $blocked = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'project-try',
                $fixture['worktree'],
                $databaseIdentifier,
                'fixture-contender',
            ]);
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $blocked['exit_code']);
            $this->assertStringContainsString('LEASE_BUSY', $blocked['stderr']);

            fwrite($holder['pipes'][0], "RELEASE\n");
            fflush($holder['pipes'][0]);
            $this->assertSame('RELEASED', $this->readLine($holder['pipes'][1]));
            $this->assertSame(0, $this->finishProcess($holder)['exit_code']);
            $holder = null;

            $after = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'project-try',
                $fixture['worktree'],
                $databaseIdentifier,
                'fixture-after',
            ]);
            $this->assertSame(0, $after['exit_code']);
            $this->assertStringContainsString('ACQUIRED', $after['stdout']);
        } finally {
            $this->terminateProcess($holder);
            @unlink($lockPath);
            @unlink(substr($lockPath, 0, -5).'.json');
            $this->removeGitWorktreeFixture($fixture);
        }
    }

    public function test_abnormal_process_exit_releases_os_lock_and_stale_metadata_does_not_block(): void
    {
        $base = $this->temporaryDirectory('lease-crash-');
        $identity = hash('sha256', 'process-crash');
        $holder = $this->startProcess([PHP_BINARY, $this->worker, 'hold', $identity, $base, 'crash-holder']);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));
            proc_terminate($holder['process']);
            $finished = $this->finishProcess($holder);
            $holder = null;
            $this->assertNotSame(0, $finished['exit_code']);

            $status = TestingDatabaseLease::statusIdentity($identity, $base);
            $this->assertFalse($status['active']);
            $this->assertTrue($status['stale_metadata']);

            $after = $this->runProcess([PHP_BINARY, $this->worker, 'try', $identity, $base, 'recovery']);
            $this->assertSame(0, $after['exit_code']);
        } finally {
            $this->terminateProcess($holder);
            $this->removeDirectory($base);
        }
    }

    public function test_bounded_project_probe_exits_after_parent_is_abnormally_terminated(): void
    {
        $fixture = $this->createGitWorktreeFixture();
        $base = $this->temporaryDirectory('lease-parent-crash-');
        $databaseIdentifier = 'bounded-parent-'.bin2hex(random_bytes(6));
        $probeLabel = 'bounded-parent-probe-'.bin2hex(random_bytes(6));
        $pidFile = $base.DIRECTORY_SEPARATOR.'probe.pid';
        $identity = TestingDatabaseLease::identityForProject(
            $fixture['repository'],
            $databaseIdentifier,
        );
        $parent = $this->startParentedProjectProbe(
            $fixture['repository'],
            $databaseIdentifier,
            $base,
            $probeLabel,
            2000,
            $pidFile,
        );
        $probePid = null;
        $probeFragments = ['project-probe-hold', $databaseIdentifier, $probeLabel];

        try {
            $probePid = $this->waitForProbePid($pidFile, 5);
            $ready = $this->readLine($parent['pipes'][1], 10);
            $this->assertSame('READY '.$probePid.' OWNED', $ready);
            $this->assertSame('match', $this->inspectExactProbe($probePid, $probeFragments));
            $this->assertTrue(TestingDatabaseLease::statusIdentity($identity, $base)['active']);

            $startedAt = hrtime(true);
            proc_terminate($parent['process']);
            $this->assertTrue($this->waitForProcessExit($parent['process'], 5));

            $blocked = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'try',
                $identity,
                $base,
                'bounded-parent-blocked',
            ], $this->environmentWithoutInheritance('testing'));
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $blocked['exit_code']);

            $finished = $this->finishProcess($parent, 1.0);
            $parent = null;
            $this->assertFalse($finished['timed_out']);
            $this->assertNotSame(0, $finished['exit_code']);

            $expiredWithinDeadline = $this->waitForLeaseInactive($identity, $base, 4.0);
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
            $this->assertTrue(
                $expiredWithinDeadline,
                'Bounded probe exceeded its wall-clock deadline; numeric-PID cleanup is intentionally unavailable.',
            );
            $this->assertLessThan(5.0, $elapsedSeconds, 'Bounded probe outlived its dead-man deadline.');
            $this->assertSame('absent', $this->inspectExactProbe($probePid, $probeFragments));

            $after = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'try',
                $identity,
                $base,
                'bounded-parent-after',
            ], $this->environmentWithoutInheritance('testing'));
            $this->assertSame(0, $after['exit_code'], $after['stderr']);
            $this->assertStringContainsString('ACQUIRED', $after['stdout']);
        } finally {
            $this->terminateProcess($parent);
            $this->waitForLeaseInactive($identity, $base, 3.0);
            $this->removeDirectory($base);
            $this->removeGitWorktreeFixture($fixture);
        }
    }

    public function test_process_harness_times_out_and_cleans_only_its_exact_probe_child(): void
    {
        $fixture = $this->createGitWorktreeFixture();
        $base = $this->temporaryDirectory('lease-harness-timeout-');
        $databaseIdentifier = 'harness-timeout-'.bin2hex(random_bytes(6));
        $probeLabel = 'harness-timeout-probe-'.bin2hex(random_bytes(6));
        $identity = TestingDatabaseLease::identityForProject(
            $fixture['repository'],
            $databaseIdentifier,
        );
        $probe = $this->startProcess([
            PHP_BINARY,
            $this->worker,
            'project-probe-hold',
            $fixture['repository'],
            $databaseIdentifier,
            $base,
            $probeLabel,
            '5000',
        ], $this->environmentWithoutInheritance('testing'));
        $probePid = null;
        $probeFragments = ['project-probe-hold', $databaseIdentifier, $probeLabel];

        try {
            $ready = $this->readLine($probe['pipes'][1], 10);
            $this->assertMatchesRegularExpression('/^READY [0-9]+ OWNED$/', $ready);
            $parts = explode(' ', $ready);
            $this->assertCount(3, $parts);
            $probePid = (int) $parts[1];
            $this->assertGreaterThan(0, $probePid);
            $this->assertSame('match', $this->inspectExactProbe($probePid, $probeFragments));
            $this->assertTrue(TestingDatabaseLease::statusIdentity($identity, $base)['active']);

            $startedAt = hrtime(true);
            $finished = $this->finishProcess($probe, 0.75);
            $probe = null;
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->assertTrue($finished['timed_out'], 'The deliberate long-lived probe must hit the harness deadline.');
            $this->assertSame('terminated', $finished['timeout_cleanup']);
            $this->assertLessThan(3.0, $elapsedSeconds, 'Harness timeout/cleanup exceeded its fixed safety bound.');
            $this->assertTrue($this->waitForLeaseInactive($identity, $base, 2.0));
            $this->assertSame('absent', $this->inspectExactProbe($probePid, $probeFragments));

            $after = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'try',
                $identity,
                $base,
                'harness-timeout-after',
            ], $this->environmentWithoutInheritance('testing'));
            $this->assertSame(0, $after['exit_code'], $after['stderr']);
            $this->assertStringContainsString('ACQUIRED', $after['stdout']);
        } finally {
            $this->terminateProcess($probe);
            $this->waitForLeaseInactive($identity, $base, 3.0);
            $this->removeDirectory($base);
            $this->removeGitWorktreeFixture($fixture);
        }
    }

    public function test_process_cleanup_has_no_numeric_pid_kill_path_and_identity_mismatch_is_read_only(): void
    {
        $source = file_get_contents(__FILE__);
        $this->assertIsString($source);
        $normalized = preg_replace('/\s+/', '', $source);
        $this->assertIsString($normalized);

        $forbidden = [
            'terminate'.'ExactProbe(',
            'GetProcess'.'ById(',
            'posix'.'_kill(',
            "['kill',"."'-9',",
        ];
        foreach ($forbidden as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $normalized,
                'Cleanup must not re-resolve a numeric PID for termination.',
            );
        }

        $currentPid = getmypid();
        $this->assertIsInt($currentPid);
        $this->assertGreaterThan(0, $currentPid);
        $this->assertSame(
            'mismatch',
            $this->inspectExactProbe($currentPid, ['probe-mismatch-'.bin2hex(random_bytes(8))]),
        );
        $this->assertSame($currentPid, getmypid(), 'Identity mismatch inspection must be observation-only.');
    }

    public function test_bounded_project_probe_rejects_missing_or_out_of_range_deadlines(): void
    {
        $base = $this->temporaryDirectory('lease-probe-deadline-');
        $databaseIdentifier = 'bounded-deadline-'.bin2hex(random_bytes(6));

        try {
            foreach (['', '99', '60001', '9999999'] as $maxHoldMs) {
                $command = [
                    PHP_BINARY,
                    $this->worker,
                    'project-probe-hold',
                    $this->root,
                    $databaseIdentifier,
                    $base,
                    'deadline-guard',
                ];
                if ($maxHoldMs !== '') {
                    $command[] = $maxHoldMs;
                }
                $result = $this->runProcess(
                    $command,
                    $this->environmentWithoutInheritance('testing'),
                );
                $this->assertSame(TestingDatabaseLease::EXIT_USAGE, $result['exit_code']);
                $this->assertStringContainsString('LEASE_WORKER_HOLD_MS_INVALID', $result['stderr']);
            }
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function test_testing_db_lease_worker_rejects_unbounded_holder_loops(): void
    {
        $source = file_get_contents($this->worker);
        $this->assertIsString($source);
        $normalized = preg_replace('/\s+/', '', $source);
        $this->assertIsString($normalized);
        $this->assertStringContainsString('project-probe-hold', $source);
        foreach (['while(true)', 'while(1)', 'for(;;)'] as $unboundedLoop) {
            $this->assertStringNotContainsString(
                $unboundedLoop,
                $normalized,
                'testing-db-lease-worker.php must not contain an unconditional unbounded holder loop.',
            );
        }
    }

    public function test_three_barrier_coordinated_competitors_produce_exactly_one_owner(): void
    {
        $base = $this->temporaryDirectory('lease-race-');
        $identity = hash('sha256', 'three-way-race');
        $processes = [];

        try {
            for ($index = 0; $index < 3; $index++) {
                $processes[$index] = $this->startProcess([
                    PHP_BINARY,
                    $this->worker,
                    'compete',
                    $identity,
                    $base,
                    'competitor-'.$index,
                ]);
            }

            foreach ($processes as $entry) {
                $this->assertSame('WAITING', $this->readLine($entry['pipes'][1]));
            }
            foreach ($processes as $entry) {
                fwrite($entry['pipes'][0], "GO\n");
                fflush($entry['pipes'][0]);
            }

            $outcomes = [];
            foreach ($processes as $index => $entry) {
                $outcomes[$index] = $this->readLine($entry['pipes'][1]);
            }

            $this->assertCount(1, array_keys($outcomes, 'ACQUIRED', true));
            $this->assertCount(2, array_keys($outcomes, 'BUSY', true));

            $ownerIndex = array_search('ACQUIRED', $outcomes, true);
            $this->assertIsInt($ownerIndex);
            fwrite($processes[$ownerIndex]['pipes'][0], "RELEASE\n");
            fflush($processes[$ownerIndex]['pipes'][0]);
            $this->assertSame('RELEASED', $this->readLine($processes[$ownerIndex]['pipes'][1]));

            foreach ($processes as $index => $entry) {
                $result = $this->finishProcess($entry);
                $processes[$index] = null;
                $this->assertSame(
                    $index === $ownerIndex ? 0 : TestingDatabaseLease::EXIT_BUSY,
                    $result['exit_code'],
                );
            }
        } finally {
            foreach ($processes as $entry) {
                $this->terminateProcess($entry);
            }
            $this->removeDirectory($base);
        }
    }

    public function test_explicit_finite_wait_acquires_after_current_owner_releases(): void
    {
        $base = $this->temporaryDirectory('lease-wait-');
        $identity = hash('sha256', 'finite-wait');
        $holder = $this->startProcess([PHP_BINARY, $this->worker, 'hold', $identity, $base, 'wait-holder']);
        $waiter = null;

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));
            $waiter = $this->startProcess([
                PHP_BINARY,
                $this->worker,
                'wait-acquire',
                $identity,
                $base,
                'bounded-waiter',
                '2000',
            ]);
            $this->assertSame('WAITING', $this->readLine($waiter['pipes'][1]));
            fwrite($waiter['pipes'][0], "GO\n");
            fflush($waiter['pipes'][0]);
            $this->assertSame('BLOCKED', $this->readLine($waiter['pipes'][1]));

            fwrite($holder['pipes'][0], "RELEASE\n");
            fflush($holder['pipes'][0]);
            $this->assertSame('RELEASED', $this->readLine($holder['pipes'][1]));
            $this->assertSame(0, $this->finishProcess($holder)['exit_code']);
            $holder = null;

            $this->assertSame('ACQUIRED', $this->readLine($waiter['pipes'][1]));
            fwrite($waiter['pipes'][0], "RELEASE\n");
            fflush($waiter['pipes'][0]);
            $this->assertSame('RELEASED', $this->readLine($waiter['pipes'][1]));
            $this->assertSame(0, $this->finishProcess($waiter)['exit_code']);
            $waiter = null;
        } finally {
            $this->terminateProcess($holder);
            $this->terminateProcess($waiter);
            $this->removeDirectory($base);
        }
    }

    public function test_status_reports_active_owner_without_releasing_or_overwriting_it(): void
    {
        $base = $this->temporaryDirectory('lease-status-process-');
        $identity = hash('sha256', 'active-status');
        $holder = $this->startProcess([PHP_BINARY, $this->worker, 'hold', $identity, $base, 'status-holder']);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));
            $status = TestingDatabaseLease::statusIdentity($identity, $base);
            $this->assertTrue($status['active']);
            $this->assertFalse($status['stale_metadata']);
            $this->assertTrue($status['metadata_valid']);
            $this->assertSame('status-holder', $status['label']);

            $secondStatus = $this->runProcess([PHP_BINARY, $this->worker, 'status', $identity, $base]);
            $this->assertSame(0, $secondStatus['exit_code']);
            $this->assertTrue(json_decode($secondStatus['stdout'], true, flags: JSON_THROW_ON_ERROR)['active']);

            $blocked = $this->runProcess([PHP_BINARY, $this->worker, 'try', $identity, $base, 'still-blocked']);
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $blocked['exit_code']);
        } finally {
            if (is_array($holder)) {
                @fwrite($holder['pipes'][0], "RELEASE\n");
                $this->finishProcess($holder);
            }
            $this->removeDirectory($base);
        }
    }

    public function test_metadata_is_atomic_valid_and_contains_only_allowed_fields_while_held(): void
    {
        $base = $this->temporaryDirectory('lease-metadata-process-');
        $identity = hash('sha256', 'metadata-process');
        $holder = $this->startProcess([PHP_BINARY, $this->worker, 'hold', $identity, $base, 'meta-holder']);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1]));
            $metadataPath = dirname(TestingDatabaseLease::lockPathForIdentity($identity, $base))
                .DIRECTORY_SEPARATOR.$identity.'.json';
            $metadata = json_decode(file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(
                ['protocol_version', 'pid', 'mode', 'started_at', 'label'],
                array_keys($metadata),
            );
            $this->assertSame('meta-holder', $metadata['label']);
            $this->assertSame([], glob(dirname($metadataPath).'/*.tmp') ?: []);
        } finally {
            if (is_array($holder)) {
                @fwrite($holder['pipes'][0], "RELEASE\n");
                $this->finishProcess($holder);
            }
            $this->removeDirectory($base);
        }
    }

    public function test_non_testing_bootstrap_does_not_create_or_acquire_a_lease(): void
    {
        $fixture = $this->createBootstrapFixture();
        $identity = TestingDatabaseLease::identityForProject(
            $fixture['repository'],
            $fixture['database_identifier'],
        );
        $lockPath = TestingDatabaseLease::lockPathForIdentity($identity);
        @unlink($lockPath);
        @unlink(substr($lockPath, 0, -5).'.json');

        try {
            $code = <<<'PHP'
putenv('APP_ENV=production');
require $argv[1];
echo isset($GLOBALS['linguacafeTestingDatabaseLease']) ? "LOCKED\n" : "UNLOCKED\n";
PHP;
            $result = $this->runProcess([
                PHP_BINARY,
                '-r',
                $code,
                $fixture['bootstrap'],
            ], $this->environmentWithoutInheritance('production'));

            $this->assertSame(0, $result['exit_code'], $result['stderr']);
            $this->assertSame('UNLOCKED', trim($result['stdout']));
            $this->assertFileDoesNotExist($lockPath);
        } finally {
            $this->removeGitWorktreeFixture($fixture);
        }
    }

    public function test_testing_bootstrap_holds_lock_exports_proof_and_releases_on_exit(): void
    {
        $fixture = $this->createBootstrapFixture();
        $identity = TestingDatabaseLease::identityForProject(
            $fixture['repository'],
            $fixture['database_identifier'],
        );
        $lockPath = TestingDatabaseLease::lockPathForIdentity($identity);
        @unlink($lockPath);
        @unlink(substr($lockPath, 0, -5).'.json');
        $entry = null;

        try {
            $code = <<<'PHP'
putenv('APP_ENV=testing');
require $argv[1];
$lease = $GLOBALS['linguacafeTestingDatabaseLease'] ?? null;
$hasProof = is_string(getenv('LINGUACAFE_TEST_DB_LEASE_TOKEN'))
    && getenv('LINGUACAFE_TEST_DB_LEASE_TOKEN') !== '';
echo ($lease instanceof Tests\Support\TestingDatabaseLease && $lease->ownsOsLock() && $hasProof)
    ? "READY\n"
    : "FAILED\n";
flush();
fgets(STDIN);
PHP;
            $entry = $this->startProcess([
                PHP_BINARY,
                '-r',
                $code,
                $fixture['bootstrap'],
            ], $this->environmentWithoutInheritance('testing'));
            $this->assertSame('READY', $this->readLine($entry['pipes'][1]));

            $status = TestingDatabaseLease::statusIdentity($identity);
            $this->assertTrue($status['active']);
            $this->assertTrue($status['metadata_valid']);

            fwrite($entry['pipes'][0], "RELEASE\n");
            fflush($entry['pipes'][0]);
            $this->assertSame(0, $this->finishProcess($entry)['exit_code']);
            $entry = null;

            $after = TestingDatabaseLease::statusIdentity($identity);
            $this->assertFalse($after['active']);
            $this->assertSame([], glob(dirname($lockPath).DIRECTORY_SEPARATOR.$identity.'.proof-*.json') ?: []);
        } finally {
            $this->terminateProcess($entry);
            @unlink($lockPath);
            @unlink(substr($lockPath, 0, -5).'.json');
            $this->removeGitWorktreeFixture($fixture);
        }
    }

    public function test_runner_transfers_child_exit_code_and_preserves_outer_lease_state(): void
    {
        $before = TestingDatabaseLease::statusForProject($this->root);
        $result = $this->runProcess([
            PHP_BINARY,
            $this->runner,
            '--label=exit-code',
            '--',
            PHP_BINARY,
            '-r',
            'exit(7);',
        ], $this->runnerEnvironment());

        $this->assertSame(7, $result['exit_code']);
        $this->assertSame('', trim($result['stderr']));

        $after = TestingDatabaseLease::statusForProject($this->root);
        if (($GLOBALS['linguacafeTestingDatabaseLease'] ?? null) instanceof TestingDatabaseLease) {
            $this->assertTrue($after['active']);
            $this->assertSame($before['pid'], $after['pid']);
            $this->assertSame($before['started_at'], $after['started_at']);
        } else {
            $this->assertFalse($after['active']);
        }
    }

    public function test_runner_fails_fast_when_another_owner_holds_the_project_lease(): void
    {
        $lease = $GLOBALS['linguacafeTestingDatabaseLease'] ?? null;
        $ownedByThisTest = false;
        if (! $lease instanceof TestingDatabaseLease) {
            $lease = TestingDatabaseLease::acquireForProject(
                $this->root,
                label: 'outer-owner',
                databaseIdentifier: 'linguacafe-fsrs-testing-mysql',
            );
            $ownedByThisTest = true;
        }

        try {
            $environment = $this->runnerEnvironment();
            foreach ([
                'LINGUACAFE_TEST_DB_LEASE_TOKEN',
                'LINGUACAFE_TEST_DB_LEASE_OWNER_PID',
                'LINGUACAFE_TEST_DB_LEASE_IDENTITY',
            ] as $name) {
                unset($environment[$name]);
            }
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=blocked-runner',
                '--',
                PHP_BINARY,
                '-r',
                'exit(0);',
            ], $environment);
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $result['exit_code']);
            $this->assertStringContainsString('LEASE_BUSY', $result['stderr']);
        } finally {
            if ($ownedByThisTest) {
                $lease->release();
            }
        }
    }

    public function test_runner_and_child_share_configured_lease_base_directory(): void
    {
        $base = $this->temporaryDirectory('lease-runner-shared-base-');
        $environment = $this->environmentWithoutInheritance('testing');
        $environment[TestingDatabaseLease::BASE_DIRECTORY_ENV] = $base;

        try {
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=shared-base-parent',
                '--',
                PHP_BINARY,
                $this->worker,
                'inherit',
                $this->root,
                $base,
                'shared-base-child',
            ], $environment);

            $this->assertSame(0, $result['exit_code'], $result['stderr']);
            $this->assertSame('INHERITED', trim($result['stdout']));
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function test_pab_acquisition_inherits_runner_lease_at_configured_base(): void
    {
        $base = $this->temporaryDirectory('lease-pab-shared-base-');
        $defaultBase = $this->temporaryDirectory('lease-pab-default-base-');
        $environment = $this->environmentWithoutInheritance('testing');
        $environment[TestingDatabaseLease::BASE_DIRECTORY_ENV] = $base;
        $environment['LINGUACAFE_TEST_DB_LEASE_DATABASE_ID_OVERRIDE'] = 'pab-lease-'.bin2hex(random_bytes(8));
        $environment['TEMP'] = $defaultBase;
        $environment['TMP'] = $defaultBase;
        $environment['TMPDIR'] = $defaultBase;
        $childCode = <<<'PHP'
require 'tests/Support/run-pab-r3-browser-acceptance.php';
if (realpath(sys_get_temp_dir()) !== realpath(getenv('TEMP'))) {
    exit(2);
}
$lease = acquirePabR3BrowserAcceptanceLease(getcwd(), 'pab-shared-base-child', 0);
try {
    echo $lease->isInherited() && ! $lease->ownsOsLock() ? 'INHERITED' : 'NEW_OWNER';
} finally {
    $lease->release();
}
PHP;

        try {
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=pab-shared-base-parent',
                '--',
                PHP_BINARY,
                '-r',
                $childCode,
            ], $environment);

            $this->assertSame(0, $result['exit_code'], $result['stderr']);
            $this->assertSame('INHERITED', trim($result['stdout']));
            $this->assertSame(['.', '..'], scandir($defaultBase));
        } finally {
            $this->removeDirectory($defaultBase);
            $this->removeDirectory($base);
        }
    }

    public function test_bootstrap_http_failure_preserves_lease_machine_code_without_stderr_constant(): void
    {
        $base = $this->temporaryDirectory('lease-bootstrap-http-');
        $router = $base.'/router.php';
        $routerCode = <<<'PHP'
<?php
ini_set('error_log', __DIR__.'/php-errors.log');
ini_set('log_errors', '1');
try {
    require %s;
    echo 'UNEXPECTED_LEASE_SUCCESS';
} catch (RuntimeException $error) {
    $previous = $error->getPrevious();
    http_response_code(503);
    echo PHP_SAPI, '|', defined('STDERR') ? 'stderr' : 'no-stderr', '|',
        $previous instanceof Tests\Support\TestingDatabaseLeaseException ? $previous->machineCode : 'WRONG_EXCEPTION';
}
PHP;

        $entry = null;
        try {
            $this->assertNotFalse(file_put_contents(
                $router,
                sprintf($routerCode, var_export($this->root.'/tests/bootstrap.php', true)),
            ));
            $reservation = stream_socket_server('tcp://127.0.0.1:0');
            $this->assertIsResource($reservation);
            $address = stream_socket_get_name($reservation, false);
            fclose($reservation);
            $this->assertIsString($address);

            $environment = $this->environmentWithoutInheritance('testing');
            $environment[TestingDatabaseLease::BASE_DIRECTORY_ENV] = $base;
            $environment['LINGUACAFE_TEST_DB_LEASE_DATABASE_ID_OVERRIDE'] = 'invalid identity!';
            unset($environment['PHP_CLI_SERVER_WORKERS']);
            $entry = $this->startProcess([PHP_BINARY, '-S', $address, '-t', $base, $router], $environment);

            $response = '';
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $connection = @stream_socket_client('tcp://'.$address, $errorCode, $errorMessage, 0.1);
                if (is_resource($connection)) {
                    try {
                        stream_set_timeout($connection, 5);
                        fwrite($connection, "GET / HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                        $response = stream_get_contents($connection, 8192);
                    } finally {
                        fclose($connection);
                    }
                    break;
                }
                usleep(25_000);
            } while (hrtime(true) < $deadline);

            proc_terminate($entry['process']);
            $result = $this->finishProcess($entry, 5.0);
            $entry = null;
            $this->assertFalse($result['timed_out']);
            $this->assertIsString($response);
            $this->assertStringContainsString('503 Service Unavailable', $response);
            $this->assertStringContainsString('cli-server|no-stderr|LEASE_DATABASE_IDENTIFIER_INVALID', $response);
            $this->assertFileExists($base.'/php-errors.log');
            $this->assertStringContainsString(
                'LEASE_ACQUIRE_FAILED code=LEASE_DATABASE_IDENTIFIER_INVALID',
                file_get_contents($base.'/php-errors.log'),
            );
            $this->assertFalse(@stream_socket_client('tcp://'.$address, $errorCode, $errorMessage, 0.1));
        } finally {
            $this->terminateProcess($entry);
            $this->removeDirectory($base);
        }
    }

    public function test_two_independent_runners_contend_on_configured_shared_base_directory(): void
    {
        $base = $this->temporaryDirectory('lease-runner-contention-');
        $environment = $this->environmentWithoutInheritance('testing');
        $environment[TestingDatabaseLease::BASE_DIRECTORY_ENV] = $base;
        $holder = $this->startProcess([
            PHP_BINARY,
            $this->runner,
            '--label=shared-base-holder',
            '--',
            PHP_BINARY,
            '-r',
            'echo "READY\\n"; flush(); usleep(1500000);',
        ], $environment);

        try {
            $this->assertSame('READY', $this->readLine($holder['pipes'][1], 5));

            $blocked = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=shared-base-blocked',
                '--',
                PHP_BINARY,
                '-r',
                'exit(0);',
            ], $environment);
            $this->assertSame(TestingDatabaseLease::EXIT_BUSY, $blocked['exit_code']);
            $this->assertStringContainsString('LEASE_BUSY', $blocked['stderr']);

            $this->assertSame(0, $this->finishProcess($holder, 3.0)['exit_code']);
            $holder = null;

            $after = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=shared-base-after',
                '--',
                PHP_BINARY,
                '-r',
                'exit(0);',
            ], $environment);
            $this->assertSame(0, $after['exit_code'], $after['stderr']);
        } finally {
            $this->terminateProcess($holder);
            $this->removeDirectory($base);
        }
    }

    public function test_runner_status_is_stable_json_and_does_not_change_owner_state(): void
    {
        $before = TestingDatabaseLease::statusForProject($this->root);
        $result = $this->runProcess([
            PHP_BINARY,
            $this->runner,
            '--status',
        ], $this->runnerEnvironment());

        $this->assertSame(0, $result['exit_code'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'active',
            'stale_metadata',
            'metadata_valid',
            'protocol_version',
            'pid',
            'mode',
            'started_at',
            'label',
        ], array_keys($payload));
        $after = TestingDatabaseLease::statusForProject($this->root);
        $this->assertSame($before['active'], $after['active']);
        $this->assertSame($before['pid'], $after['pid']);
        $this->assertSame($before['started_at'], $after['started_at']);
    }

    public function test_runner_rejects_out_of_range_wait_as_usage_error(): void
    {
        foreach (['3600001', '999999999999999999999999'] as $invalidWait) {
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--wait-ms='.$invalidWait,
                '--',
                PHP_BINARY,
                '-r',
                'exit(0);',
            ], $this->runnerEnvironment());
            $this->assertSame(TestingDatabaseLease::EXIT_USAGE, $result['exit_code']);
            $this->assertStringContainsString('LEASE_RUNNER_WAIT_INVALID', $result['stderr']);
        }
    }

    public function test_runner_rejects_artisan_serve_before_spawning_a_descendant_server_tree(): void
    {
        $before = TestingDatabaseLease::statusForProject($this->root);
        foreach ([
            ['serve'],
            ['--env=testing', 'serve'],
        ] as $artisanArguments) {
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=browser-server-must-use-pab',
                '--',
                PHP_BINARY,
                'artisan',
                ...$artisanArguments,
                '--host=127.0.0.1',
                '--port=8999',
            ], $this->runnerEnvironment());

            $this->assertSame(TestingDatabaseLease::EXIT_USAGE, $result['exit_code']);
            $this->assertStringContainsString('LEASE_RUNNER_ARTISAN_SERVE_REQUIRES_PAB', $result['stderr']);
        }

        $after = TestingDatabaseLease::statusForProject($this->root);
        $this->assertSame($before['active'], $after['active']);
        $this->assertSame($before['pid'], $after['pid']);
        $this->assertSame($before['started_at'], $after['started_at']);
    }

    public function test_runner_allows_pab_child_to_own_nested_artisan_serve_arguments(): void
    {
        $base = $this->temporaryDirectory('lease-pab-wrapper-');
        $fakePab = $base.'/run-pab-r3-browser-acceptance.php';
        file_put_contents(
            $fakePab,
            '<?php exit(($argv[1] ?? null) === "--" && ($argv[3] ?? null) === "artisan" && ($argv[4] ?? null) === "serve" ? 0 : 1);',
        );

        try {
            $result = $this->runProcess([
                PHP_BINARY,
                $this->runner,
                '--label=pab-wrapper',
                '--',
                PHP_BINARY,
                $fakePab,
                '--',
                PHP_BINARY,
                'artisan',
                'serve',
            ], $this->runnerEnvironment());

            $this->assertSame(0, $result['exit_code'], $result['stderr']);
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function test_runner_child_proves_inheritance_without_self_deadlock(): void
    {
        $result = $this->runProcess([
            PHP_BINARY,
            $this->runner,
            '--label=inherit-parent',
            '--',
            PHP_BINARY,
            $this->worker,
            'inherit',
            $this->root,
            '',
            'inherit-child',
        ], $this->runnerEnvironment());

        $this->assertSame(0, $result['exit_code'], $result['stderr']);
        $this->assertSame('INHERITED', trim($result['stdout']));
    }

    public function test_windows_ctrl_c_stops_runner_and_ctrl_c_ignoring_child(): void
    {
        if (PHP_OS_FAMILY !== 'Windows'
            || ! function_exists('sapi_windows_generate_ctrl_event')
            || ! defined('PHP_WINDOWS_EVENT_CTRL_C')
        ) {
            $this->markTestSkipped('Windows console control-event API is unavailable.');
        }

        $before = TestingDatabaseLease::statusForProject($this->root);
        $childCode = <<<'PHP'
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(static fn (int $event): bool => true);
}
echo "CHILD_READY\n";
flush();
while (true) {
    usleep(100000);
}
PHP;
        $entry = $this->startProcess([
            PHP_BINARY,
            $this->runner,
            '--label=ctrl-c-test',
            '--',
            PHP_BINARY,
            '-r',
            $childCode,
        ], $this->runnerEnvironment(), ['create_process_group' => true]);

        try {
            $this->assertSame('CHILD_READY', $this->readLine($entry['pipes'][1], 10));
            $status = proc_get_status($entry['process']);
            $this->assertIsArray($status);
            $this->assertTrue($status['running']);
            $this->assertTrue(sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_C, $status['pid']));
            $this->assertTrue($this->waitForProcessExit($entry['process'], 10));
            $this->finishProcess($entry);
            $entry = null;

            $after = TestingDatabaseLease::statusForProject($this->root);
            $this->assertSame($before['active'], $after['active']);
            $this->assertSame($before['pid'], $after['pid']);
            $this->assertSame($before['started_at'], $after['started_at']);
        } finally {
            $this->terminateProcess($entry);
        }
    }

    public function test_windows_pab_parent_ctrl_break_reports_cancellation_not_unknown_child_exit(): void
    {
        if (PHP_OS_FAMILY !== 'Windows'
            || ! function_exists('sapi_windows_generate_ctrl_event')
            || ! defined('PHP_WINDOWS_EVENT_CTRL_BREAK')
        ) {
            $this->markTestSkipped('Windows console control-event API is unavailable.');
        }

        $parentCode = <<<'PHP'
require 'tests/Support/run-pab-r3-browser-acceptance.php';
$cancelled = installPabR3BrowserAcceptanceCancellationProbe();
try {
    $childCode = 'echo "CHILD_READY", PHP_EOL; fflush(STDOUT); usleep(4000000); exit(17);';
    exit(runPabR3BrowserAcceptanceChild([PHP_BINARY, '-r', $childCode], getenv(), getcwd(), $cancelled));
} catch (PabR3BrowserAcceptanceFailure $error) {
    echo $error->machineCode, PHP_EOL;
    fflush(STDOUT);
    exit($error->exitCode);
}
PHP;
        $entry = $this->startProcess(
            [PHP_BINARY, '-r', $parentCode],
            options: ['create_process_group' => true],
        );

        try {
            $this->assertSame('CHILD_READY', $this->readLine($entry['pipes'][1], 10));
            $status = proc_get_status($entry['process']);
            $this->assertTrue($status['running']);
            $this->assertTrue(sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_BREAK, $status['pid']));
            $this->assertSame('PAB_R3_CANCELLED', $this->readLine($entry['pipes'][1], 10));
            $result = $this->finishProcess($entry, 10.0);
            $entry = null;
            $this->assertFalse($result['timed_out']);
            $this->assertSame(130, $result['exit_code']);
        } finally {
            $this->terminateProcess($entry);
        }
    }

    public function test_inheritance_rejects_protocol_mismatch_even_with_a_valid_random_token(): void
    {
        $base = $this->temporaryDirectory('lease-protocol-');
        $lease = TestingDatabaseLease::acquireForProject(
            $this->root,
            label: 'protocol-parent',
            databaseIdentifier: 'linguacafe-fsrs-testing-mysql',
            leaseBaseDirectory: $base,
        );

        try {
            $proofEnvironment = $lease->createInheritanceProof();
            $metadataPath = dirname(TestingDatabaseLease::lockPathForIdentity($lease->identity(), $base))
                .DIRECTORY_SEPARATOR.$lease->identity().'.json';
            $metadata = json_decode(file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
            $metadata['protocol_version'] = 'older-protocol';
            file_put_contents($metadataPath, json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $environment = getenv();
            if (! is_array($environment)) {
                $environment = [];
            }
            $environment = array_merge($environment, $proofEnvironment);
            $result = $this->runProcess([
                PHP_BINARY,
                $this->worker,
                'inherit',
                $this->root,
                $base,
                'protocol-child',
            ], $environment);

            $this->assertSame(TestingDatabaseLease::EXIT_UNAVAILABLE, $result['exit_code']);
            $this->assertStringContainsString('LEASE_INHERIT_PROOF_INVALID', $result['stderr']);
        } finally {
            $lease->release();
            $this->removeDirectory($base);
        }
    }

    public function test_inheritance_rejects_identity_token_pid_and_missing_proof_tampering(): void
    {
        $cases = [
            'identity' => 'LEASE_INHERIT_IDENTITY_MISMATCH',
            'token' => 'LEASE_INHERIT_PROOF_INVALID',
            'pid' => 'LEASE_INHERIT_PROOF_INVALID',
            'missing-proof' => 'LEASE_INHERIT_PROOF_INVALID',
        ];

        foreach ($cases as $case => $expectedCode) {
            $base = $this->temporaryDirectory('lease-inherit-negative-');
            $lease = TestingDatabaseLease::acquireForProject(
                $this->root,
                label: 'negative-parent-'.$case,
                databaseIdentifier: 'linguacafe-fsrs-testing-mysql',
                leaseBaseDirectory: $base,
            );

            try {
                $proofEnvironment = $lease->createInheritanceProof();
                $token = $proofEnvironment['LINGUACAFE_TEST_DB_LEASE_TOKEN'];
                $proofPath = dirname(TestingDatabaseLease::lockPathForIdentity($lease->identity(), $base))
                    .DIRECTORY_SEPARATOR.$lease->identity().'.proof-'.hash('sha256', $token).'.json';

                if ($case === 'identity') {
                    $proofEnvironment['LINGUACAFE_TEST_DB_LEASE_IDENTITY'] = hash('sha256', 'wrong-identity');
                } elseif ($case === 'token') {
                    $proofEnvironment['LINGUACAFE_TEST_DB_LEASE_TOKEN'] = 'tampered-token';
                } elseif ($case === 'pid') {
                    $proofEnvironment['LINGUACAFE_TEST_DB_LEASE_OWNER_PID'] = (string) (getmypid() + 100_000);
                } else {
                    unlink($proofPath);
                }

                $environment = getenv();
                if (! is_array($environment)) {
                    $environment = [];
                }
                $result = $this->runProcess([
                    PHP_BINARY,
                    $this->worker,
                    'inherit',
                    $this->root,
                    $base,
                    'negative-child-'.$case,
                ], array_merge($environment, $proofEnvironment));

                $this->assertSame(TestingDatabaseLease::EXIT_UNAVAILABLE, $result['exit_code'], $case);
                $this->assertStringContainsString($expectedCode, $result['stderr'], $case);
            } finally {
                $lease->release();
                $this->removeDirectory($base);
            }
        }
    }

    public function test_non_testing_runner_fails_without_changing_current_lease_state(): void
    {
        $before = TestingDatabaseLease::statusForProject($this->root);
        $environment = $this->runnerEnvironment();
        $environment['APP_ENV'] = 'production';

        $result = $this->runProcess([
            PHP_BINARY,
            $this->runner,
            '--',
            PHP_BINARY,
            '-r',
            'exit(0);',
        ], $environment);
        $this->assertSame(TestingDatabaseLease::EXIT_NOT_TESTING, $result['exit_code']);
        $this->assertStringContainsString('LEASE_ENV_NOT_TESTING', $result['stderr']);

        $after = TestingDatabaseLease::statusForProject($this->root);
        $this->assertSame($before['active'], $after['active']);
        $this->assertSame($before['pid'], $after['pid']);
        $this->assertSame($before['started_at'], $after['started_at']);
    }

    /** @return array{root: string, repository: string, worktree: string} */
    private function createGitWorktreeFixture(): array
    {
        $root = $this->temporaryDirectory('lease-process-git-');
        $repository = $root.DIRECTORY_SEPARATOR.'repository';
        $worktree = $root.DIRECTORY_SEPARATOR.'worktree';
        mkdir($repository, 0700, true);

        foreach ([
            ['git', 'init', '--quiet', $repository],
            [
                'git', '-C', $repository,
                '-c', 'user.name=Lease Process Test',
                '-c', 'user.email=lease-process@example.test',
                'commit', '--quiet', '--allow-empty', '-m', 'fixture',
            ],
            [
                'git', '-C', $repository,
                'remote', 'add', 'origin', 'https://example.test/linguacafe.git',
            ],
            [
                'git', '-C', $repository,
                'worktree', 'add', '--quiet', '--detach', $worktree, 'HEAD',
            ],
        ] as $command) {
            $result = $this->runProcess($command);
            $this->assertSame(0, $result['exit_code'], $result['stderr']);
        }

        return compact('root', 'repository', 'worktree');
    }

    /** @return array{root: string, repository: string, worktree: string, bootstrap: string, database_identifier: string} */
    private function createBootstrapFixture(): array
    {
        $fixture = $this->createGitWorktreeFixture();
        $databaseIdentifier = 'bootstrap-fixture-'.bin2hex(random_bytes(6));
        $supportDirectory = $fixture['repository'].DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Support';
        $vendorDirectory = $fixture['repository'].DIRECTORY_SEPARATOR.'vendor';
        mkdir($supportDirectory, 0700, true);
        mkdir($vendorDirectory, 0700, true);
        copy(
            $this->root.'/tests/Support/TestingDatabaseLease.php',
            $supportDirectory.DIRECTORY_SEPARATOR.'TestingDatabaseLease.php',
        );
        $bootstrap = $fixture['repository'].DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'bootstrap.php';
        copy($this->root.'/tests/bootstrap.php', $bootstrap);
        file_put_contents($vendorDirectory.DIRECTORY_SEPARATOR.'autoload.php', "<?php\n");
        file_put_contents(
            $fixture['repository'].DIRECTORY_SEPARATOR.'phpunit.xml',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            .'<phpunit><php>'
            .'<env name="APP_ENV" value="testing"/>'
            ."<env name=\"TESTING_DB_LEASE_DATABASE_ID\" value=\"{$databaseIdentifier}\"/>"
            .'<env name="TESTING_DB_LEASE_WAIT_MS" value="0"/>'
            ."</php></phpunit>\n",
        );

        return [
            ...$fixture,
            'bootstrap' => $bootstrap,
            'database_identifier' => $databaseIdentifier,
        ];
    }

    /** @param array{root: string, repository: string, worktree: string} $fixture */
    private function removeGitWorktreeFixture(array $fixture): void
    {
        if (is_dir($fixture['repository']) && is_dir($fixture['worktree'])) {
            $this->runProcess([
                'git', '-C', $fixture['repository'],
                'worktree', 'remove', $fixture['worktree'],
            ]);
        }
        $this->removeDirectory($fixture['root']);
    }

    /** @return array<string, string> */
    private function environmentWithoutInheritance(string $appEnvironment): array
    {
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }
        foreach ([
            'LINGUACAFE_TEST_DB_LEASE_TOKEN',
            'LINGUACAFE_TEST_DB_LEASE_OWNER_PID',
            'LINGUACAFE_TEST_DB_LEASE_IDENTITY',
        ] as $name) {
            unset($environment[$name]);
        }
        $environment['APP_ENV'] = $appEnvironment;

        return $environment;
    }

    /** @return array<string, string> */
    private function runnerEnvironment(): array
    {
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }
        $environment['APP_ENV'] = 'testing';

        return $environment;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $environment
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startProcess(
        array $command,
        ?array $environment = null,
        array $options = [],
    ): array {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            $this->root,
            $environment,
            ['bypass_shell' => true, ...$options],
        );
        $this->assertIsResource($process, 'Could not start lease process.');

        return compact('process', 'pipes');
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startParentedProjectProbe(
        string $projectRoot,
        string $databaseIdentifier,
        string $baseDirectory,
        string $label,
        int $maxHoldMs,
        string $pidFile,
    ): array {
        $parentCode = <<<'PHP'
$worker = $argv[1] ?? '';
$projectRoot = $argv[2] ?? '';
$databaseIdentifier = $argv[3] ?? '';
$baseDirectory = $argv[4] ?? '';
$label = $argv[5] ?? '';
$maxHoldMs = $argv[6] ?? '';
$pidFile = $argv[7] ?? '';
$child = proc_open(
    [
        PHP_BINARY,
        $worker,
        'project-probe-hold',
        $projectRoot,
        $databaseIdentifier,
        $baseDirectory,
        $label,
        $maxHoldMs,
    ],
    [
        0 => ['file', 'php://stdin', 'r'],
        1 => ['file', 'php://stdout', 'w'],
        2 => ['file', 'php://stderr', 'w'],
    ],
    $pipes,
    getcwd(),
    null,
    ['bypass_shell' => true],
);
if (! is_resource($child)) {
    fwrite(STDERR, "PARENT_CHILD_START_FAILED\n");
    exit(70);
}
$status = proc_get_status($child);
$childPid = is_array($status) ? ($status['pid'] ?? null) : null;
if (! is_int($childPid) || $childPid <= 0 || $pidFile === '') {
    @proc_terminate($child, 9);
    @proc_close($child);
    fwrite(STDERR, "PARENT_CHILD_IDENTITY_FAILED\n");
    exit(71);
}
$pidTemp = $pidFile.'.tmp-'.getmypid();
if (file_put_contents($pidTemp, (string) $childPid."\n", LOCK_EX) === false
    || ! @rename($pidTemp, $pidFile)
) {
    @unlink($pidTemp);
    @proc_terminate($child, 9);
    @proc_close($child);
    fwrite(STDERR, "PARENT_CHILD_IDENTITY_FAILED\n");
    exit(71);
}
$outerDeadline = hrtime(true) + (((int) $maxHoldMs + 5000) * 1_000_000);
while (hrtime(true) < $outerDeadline) {
    $status = proc_get_status($child);
    if (! is_array($status) || ! ($status['running'] ?? false)) {
        @proc_close($child);
        exit(0);
    }
    usleep(50_000);
}
@proc_terminate($child);
$killDeadline = hrtime(true) + 1_000_000_000;
do {
    $status = proc_get_status($child);
    if (! is_array($status) || ! ($status['running'] ?? false)) {
        break;
    }
    usleep(50_000);
} while (hrtime(true) < $killDeadline);
$status = proc_get_status($child);
if (is_array($status) && ($status['running'] ?? false)) {
    @proc_terminate($child, 9);
}
@proc_close($child);
PHP;

        return $this->startProcess([
            PHP_BINARY,
            '-r',
            $parentCode,
            '--',
            $this->worker,
            $projectRoot,
            $databaseIdentifier,
            $baseDirectory,
            $label,
            (string) $maxHoldMs,
            $pidFile,
        ], $this->environmentWithoutInheritance('testing'));
    }

    private function waitForProbePid(string $pidFile, int $timeoutSeconds): int
    {
        $deadline = hrtime(true) + ($timeoutSeconds * 1_000_000_000);
        do {
            if (is_file($pidFile)) {
                $contents = trim((string) file_get_contents($pidFile));
                if (ctype_digit($contents) && (int) $contents > 0) {
                    return (int) $contents;
                }
            }
            usleep(25_000);
        } while (hrtime(true) < $deadline);

        $this->fail('Timed out before the parent published the exact task-owned probe PID.');
    }

    /** @param list<string> $expectedFragments */
    private function inspectExactProbe(int $pid, array $expectedFragments): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $fragmentLiterals = array_map(
                static fn (string $fragment): string => "'".str_replace("'", "''", $fragment)."'",
                $expectedFragments,
            );
            $script = '$TargetProcessId = '.$pid."\n"
                .'$fragments = @('.implode(', ', $fragmentLiterals).")\n"
                . <<<'POWERSHELL'
$process = Get-CimInstance Win32_Process -Filter ("ProcessId = {0}" -f $TargetProcessId) -ErrorAction SilentlyContinue
if ($null -eq $process) {
    Write-Output 'ABSENT'
    exit 0
}
$commandLine = [string] $process.CommandLine
foreach ($fragment in $fragments) {
    if ([string]::IsNullOrEmpty($fragment) -or -not $commandLine.Contains($fragment)) {
        Write-Output 'MISMATCH'
        exit 0
    }
}
Write-Output 'MATCH'
POWERSHELL;
            $result = $this->runProcess([
                'powershell.exe',
                '-NoProfile',
                '-NonInteractive',
                '-Command',
                $script,
            ], null, 3.0);
            if ($result['timed_out']) {
                return 'inspection-timeout';
            }

            return strtolower(trim($result['stdout']));
        }

        $commandLine = null;
        $procCommandLine = '/proc/'.$pid.'/cmdline';
        if (is_readable($procCommandLine)) {
            $contents = file_get_contents($procCommandLine);
            if ($contents === false || $contents === '') {
                return 'absent';
            }
            $commandLine = str_replace("\0", ' ', $contents);
        } else {
            $result = $this->runProcess(['ps', '-p', (string) $pid, '-o', 'command='], null, 2.0);
            if ($result['timed_out']) {
                return 'inspection-timeout';
            }
            if ($result['exit_code'] !== 0 || trim($result['stdout']) === '') {
                return 'absent';
            }
            $commandLine = $result['stdout'];
        }

        foreach ($expectedFragments as $fragment) {
            if ($fragment === '' || ! str_contains($commandLine, $fragment)) {
                return 'mismatch';
            }
        }

        return 'match';
    }

    private function waitForLeaseInactive(string $identity, string $base, float $timeoutSeconds): bool
    {
        $deadline = hrtime(true) + max(1, (int) round($timeoutSeconds * 1_000_000_000));
        do {
            if (! TestingDatabaseLease::statusIdentity($identity, $base)['active']) {
                return true;
            }
            usleep(25_000);
        } while (hrtime(true) < $deadline);

        return ! TestingDatabaseLease::statusIdentity($identity, $base)['active'];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $environment
     * @return array{exit_code: int, stdout: string, stderr: string, timed_out: bool, timeout_cleanup: ?string}
     */
    private function runProcess(
        array $command,
        ?array $environment = null,
        float $timeoutSeconds = 15.0,
    ): array {
        $stdoutPath = tempnam(sys_get_temp_dir(), 'lease-stdout-');
        $stderrPath = tempnam(sys_get_temp_dir(), 'lease-stderr-');
        $this->assertIsString($stdoutPath);
        $this->assertIsString($stderrPath);
        $process = null;
        $stdin = null;
        $observedExitCode = null;
        $timedOut = false;

        try {
            $process = proc_open(
                $command,
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $stderrPath, 'w'],
                ],
                $pipes,
                $this->root,
                $environment,
                ['bypass_shell' => true],
            );
            $this->assertIsResource($process, 'Could not start lease process.');
            $stdin = $pipes[0] ?? null;
            if (is_resource($stdin)) {
                fclose($stdin);
                $stdin = null;
            }

            $deadline = hrtime(true) + max(1, (int) round($timeoutSeconds * 1_000_000_000));
            do {
                $status = proc_get_status($process);
                if (is_array($status)
                    && ! ($status['running'] ?? false)
                    && is_int($status['exitcode'] ?? null)
                    && $status['exitcode'] !== -1
                ) {
                    $observedExitCode = $status['exitcode'];
                }
                if (! is_array($status) || ! ($status['running'] ?? false)) {
                    break;
                }
                if (hrtime(true) >= $deadline) {
                    $timedOut = true;
                    @proc_terminate($process);
                    if (! $this->waitForProcessExit($process, 1)) {
                        @proc_terminate($process, 9);
                        $this->waitForProcessExit($process, 1);
                    }
                    break;
                }
                usleep(25_000);
            } while (true);

            $status = proc_get_status($process);
            if (is_array($status)
                && ! ($status['running'] ?? false)
                && is_int($status['exitcode'] ?? null)
                && $status['exitcode'] !== -1
            ) {
                $observedExitCode = $status['exitcode'];
            }
            $closeExitCode = proc_close($process);
            $process = null;
            $exitCode = $closeExitCode !== -1 ? $closeExitCode : ($observedExitCode ?? -1);
            $stdout = (string) file_get_contents($stdoutPath);
            $stderr = (string) file_get_contents($stderrPath);

            return [
                'exit_code' => $exitCode,
                'stdout' => $stdout,
                'stderr' => $stderr,
                'timed_out' => $timedOut,
                'timeout_cleanup' => null,
            ];
        } finally {
            if (is_resource($stdin)) {
                fclose($stdin);
            }
            if (is_resource($process)) {
                @proc_terminate($process, 9);
                if ($this->waitForProcessExit($process, 1)) {
                    @proc_close($process);
                }
            }
            @unlink($stdoutPath);
            @unlink($stderrPath);
        }
    }

    /**
     * @param  array{process: resource, pipes: array<int, resource>}  $entry
     * @return array{exit_code: int, stdout: string, stderr: string, timed_out: bool, timeout_cleanup: ?string}
     */
    private function finishProcess(
        array $entry,
        float $timeoutSeconds = 15.0,
    ): array {
        $deadline = hrtime(true) + max(1, (int) round($timeoutSeconds * 1_000_000_000));
        $timedOut = false;
        $timeoutCleanup = null;
        $observedExitCode = null;

        do {
            $status = proc_get_status($entry['process']);
            if (is_array($status)
                && ! ($status['running'] ?? false)
                && is_int($status['exitcode'] ?? null)
                && $status['exitcode'] !== -1
            ) {
                $observedExitCode = $status['exitcode'];
            }
            if (! is_array($status) || ! ($status['running'] ?? false)) {
                break;
            }
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            usleep(25_000);
        } while (true);

        if ($timedOut) {
            $timeoutCleanup = $this->terminateOwnedProcessInstance($entry['process']);
        }

        $status = proc_get_status($entry['process']);
        if (is_array($status) && ($status['running'] ?? false)) {
            $this->terminateOwnedProcessInstance($entry['process']);
        }

        foreach ($entry['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_get_status($entry['process']);
        if (is_array($status)
            && ! ($status['running'] ?? false)
            && is_int($status['exitcode'] ?? null)
            && $status['exitcode'] !== -1
        ) {
            $observedExitCode = $status['exitcode'];
        }
        $closeExitCode = proc_close($entry['process']);
        $exitCode = $closeExitCode !== -1 ? $closeExitCode : ($observedExitCode ?? -1);

        return [
            'exit_code' => $exitCode,
            'stdout' => '',
            'stderr' => '',
            'timed_out' => $timedOut,
            'timeout_cleanup' => $timeoutCleanup,
        ];
    }

    /** @param resource $process */
    private function terminateOwnedProcessInstance($process): string
    {
        $status = proc_get_status($process);
        if (! is_array($status) || ! ($status['running'] ?? false)) {
            return 'absent';
        }

        @proc_terminate($process);
        if ($this->waitForProcessExit($process, 1)) {
            return 'terminated';
        }

        @proc_terminate($process, 9);

        return $this->waitForProcessExit($process, 1)
            ? 'terminated'
            : 'termination-timeout';
    }

    /** @param array{process: resource, pipes: array<int, resource>}|null $entry */
    private function terminateProcess(?array $entry): void
    {
        if (! is_array($entry) || ! is_resource($entry['process'])) {
            return;
        }
        @proc_terminate($entry['process']);
        $this->finishProcess($entry, 2.0);
    }

    /** @param resource $process */
    private function waitForProcessExit($process, int $timeoutSeconds): bool
    {
        $deadline = hrtime(true) + ($timeoutSeconds * 1_000_000_000);
        do {
            $status = proc_get_status($process);
            if (! is_array($status) || ! ($status['running'] ?? false)) {
                return true;
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        return false;
    }

    /** @param resource $stream */
    private function readLine($stream, int $timeoutSeconds = 5): string
    {
        $read = [$stream];
        $write = [];
        $except = [];
        $ready = stream_select($read, $write, $except, $timeoutSeconds);
        $this->assertSame(1, $ready, 'Timed out waiting for deterministic lease process signal.');
        $line = fgets($stream);
        $this->assertIsString($line, 'Lease process closed without a signal.');

        return trim($line);
    }

    private function temporaryDirectory(string $prefix): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8));
        mkdir($path, 0700, true);

        return $path;
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path) || is_link($path)) {
            return;
        }
        $items = array_diff(scandir($path) ?: [], ['.', '..']);
        foreach ($items as $item) {
            $itemPath = $path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($itemPath) && ! is_link($itemPath)) {
                $this->removeDirectory($itemPath);
            } else {
                @unlink($itemPath);
            }
        }
        @rmdir($path);
    }
}
