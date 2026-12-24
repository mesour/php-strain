<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strain\Tests\Support\FixturePhpunit;

/**
 * The adapter changes PHPUnit's global state (configuration registry, sealed event facade),
 * so every scenario runs in a fresh PHP process that loads the fixture project like the worker will.
 */
final class PhpUnitAdapterTest extends TestCase
{
    private const CALC = 'Fixture\Tests\CalcTest';
    private const HOOKS = 'Fixture\Tests\ClassHooksTest';
    private const DEPENDS = 'Fixture\Tests\DependsTest';
    private const OUTCOMES = 'Fixture\TestsOutcomes\OutcomesTest';
    private const BROKEN = 'Fixture\TestsOutcomes\BrokenClassSetUpTest';
    private const BROKEN_TEARDOWN = 'Fixture\TestsOutcomes\BrokenClassTearDownTest';
    private const SETUP_ERROR = 'Fixture\TestsOutcomes\SetUpErrorTest';
    private const ISSUES = 'Fixture\TestsIssues\IssuesTest';
    private const ISSUE_FILTER = 'Fixture\TestsIssueFilter\IssueFilterTest';
    private const BASELINE = 'Fixture\TestsBaseline\BaselineTest';
    private const TRIGGER = 'Fixture\TestsDeprecationTrigger\DeprecationTriggerTest';
    private const ANNOTATION_DEPENDS = 'Fixture\TestsAnnotationDepends\AnnotationDependsTest';

    /** A project autoloader with nothing of PHPUnit but its 9.6 Version class (9.6 has no majorVersionNumber()). */
    private const PHPUNIT_9_AUTOLOAD = <<<'PHP'
        <?php
        namespace PHPUnit\Runner;
        final class Version
        {
            public static function id(): string { return '9.6.0'; }
            public static function series(): string { return '9.6'; }
            public static function getVersionString(): string { return 'PHPUnit 9.6.0 by Sebastian Bergmann and contributors.'; }
        }
        PHP;

    /** The Version class of a future major, with the 11.5 surface. */
    private const PHPUNIT_14_AUTOLOAD = <<<'PHP'
        <?php
        namespace PHPUnit\Runner;
        final class Version
        {
            public static function id(): string { return '14.0.1'; }
            public static function series(): string { return '14.0'; }
            public static function majorVersionNumber(): int { return 14; }
            public static function getVersionString(): string { return 'PHPUnit 14.0.1 by Sebastian Bergmann and contributors.'; }
        }
        PHP;

    /** The Version class of a PHPUnit 10 or 11 minor below the supported one. */
    private const PHPUNIT_MINOR_AUTOLOAD = <<<'PHP'
        <?php
        namespace PHPUnit\Runner;
        final class Version
        {
            public static function id(): string { return '%1$s'; }
            public static function majorVersionNumber(): int { return (int) explode('.', '%1$s')[0]; }
            public static function getVersionString(): string { return 'PHPUnit %1$s by Sebastian Bergmann and contributors.'; }
        }
        PHP;

    /** The Version class of PHPUnit 5 and older, before namespaces. */
    private const PHPUNIT_5_AUTOLOAD = <<<'PHP'
        <?php
        class PHPUnit_Runner_Version
        {
            public static function id() { return '5.7.27'; }
            public static function series() { return '5.7'; }
            public static function getVersionString() { return 'PHPUnit 5.7.27 by Sebastian Bergmann and contributors.'; }
        }
        PHP;

    /** Scenario code: builds and runs every class, $order holds the started tests in PHPUnit's notation (Class::test#set). */
    private const RUN_ALL = <<<'PHP'
        $order = [];
        foreach (array_keys($adapter->build()) as $class) {
            foreach ($run($class) as $event) {
                if ($event[0] === 'start') {
                    $order[] = preg_replace('/ with data set "(.*)"$/', '#$1', $event[1]);
                }
            }
        }
        PHP;

    /** Scenario code: builds and runs every class, $outcomes holds test id => outcome. */
    private const RUN_ALL_OUTCOMES = <<<'PHP'
        $outcomes = [];
        foreach (array_keys($adapter->build()) as $class) {
            $adapter->runClass(
                $class,
                null,
                static function (): void {},
                static function (string $id, \Strain\Runtime\Outcome $o) use (&$outcomes): void { $outcomes[$id] = $o->value; },
            );
        }

        PHP;

    /** Scenario body: builds and returns the class and message of what build() threw, or 'built'. */
    private const BUILD_FAILURE = <<<'PHP'
        try {
            $adapter->build();
        } catch (\Strain\Runtime\BaselineFailed | \Strain\Runtime\UnsupportedSuite $e) {
            return (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage();
        }
        return 'built';
        PHP;

    /**
     * Scenario body: builds, runs every class build() returns and returns what build() returned, the fallback and
     * excluded tests, the outcome of every test that ran (test id => outcome) and the dependencies.
     */
    private const CLASSIFY = <<<'PHP'
        $built = $adapter->build();
        $ran = [];
        foreach (array_keys($built) as $class) {
            foreach ($run($class) as $event) {
                if ($event[0] === 'end') {
                    $ran[$event[1]] = $event[2];
                }
            }
        }
        return ['build' => $built, 'fallback' => $adapter->fallbackTests(), 'excluded' => $adapter->excludedTests(), 'ran' => $ran, 'depends' => $adapter->dependencies()];
        PHP;

    /**
     * Scenario helper: runs one class and records start/end events in callback order;
     * $ok holds what the last runClass() returned.
     */
    private const RUN = <<<'PHP'
        $ok = null;
        $run = static function (string $class, ?array $only = null) use ($adapter, &$ok): array {
            $events = [];
            $ok = $adapter->runClass(
                $class,
                $only,
                static function (string $id) use (&$events): void { $events[] = ['start', $id]; },
                static function (string $id, \Strain\Runtime\Outcome $o, float $ms) use (&$events): void {
                    if ($ms < 0) { throw new \LogicException('negative duration'); }
                    $events[] = ['end', $id, $o->value];
                },
            );
            return $events;
        };
        PHP;

    /** @var list<string> what PHP logged in the last scenario, see scenario() */
    private array $phpLog = [];

    public function testBuildListsTestsFromPhpunitXmlInOrder(): void
    {
        $tests = $this->scenario('phpunit.xml', 'return $adapter->build();');

        self::assertSame([
            self::CALC => [
                self::CALC . '::testAdd',
                self::CALC . '::testAddWithProvider with data set "zeros"',
                self::CALC . '::testAddWithProvider with data set "positive"',
                self::CALC . '::testAddWithProvider with data set "negative"',
                self::CALC . '::testMax',
                self::CALC . '::testBothIsFalseWhenFirstIsFalse',
                self::CALC . '::testEchoingTest',
            ],
            self::HOOKS => [
                self::HOOKS . '::testFirstUsesSharedFixture',
                self::HOOKS . '::testSecondUsesSharedFixture',
            ],
            self::DEPENDS => [
                self::DEPENDS . '::testProducer',
                self::DEPENDS . '::testConsumer',
                self::DEPENDS . '::testSecondConsumer',
                self::DEPENDS . '::testIndependent',
            ],
        ], $tests);
    }

    public function testRunClassReportsOutcomes(): void
    {
        $events = $this->scenario('phpunit.outcomes.xml', '$adapter->build(); return $run(\'' . self::OUTCOMES . '\');');

        $o = self::OUTCOMES;
        self::assertSame([
            ['start', "$o::testPasses"], ['end', "$o::testPasses", 'pass'],
            ['start', "$o::testFails"], ['end', "$o::testFails", 'fail'],
            ['start', "$o::testThrows"], ['end', "$o::testThrows", 'fail'],
            ['start', "$o::testTriggersWarning"], ['end', "$o::testTriggersWarning", 'warned'],
            ['start', "$o::testIsSkipped"], ['end', "$o::testIsSkipped", 'skipped'],
        ], $events);
    }

    /**
     * Infection decides by PHPUnit's exit code and adds failOnRisky and failOnWarning to phpunit.xml
     * when they are missing; the other failOn* settings keep PHPUnit's defaults. Suppressed warnings
     * never count, as PHPUnit's own issue filter drops them.
     */
    public function testIssuesFailTheTestAsInfectionsPhpunitRunWould(): void
    {
        $events = $this->scenario('phpunit.issues.xml', '$adapter->build(); return $run(\'' . self::ISSUES . '\');');

        self::assertSame([
            'testSuppressedWarning' => 'pass',
            'testPhpWarning' => 'warned',
            'testUserWarning' => 'warned',
            'testRisky' => 'warned',
            'testDeprecation' => 'pass',
            'testNotice' => 'pass',
            'testSkipped' => 'skipped',
        ], self::endOutcomes($events, self::ISSUES));
    }

    public function testExplicitFailOnSettingsOfPhpunitXmlAreKept(): void
    {
        $events = $this->scenario('phpunit.issues-explicit.xml', '$adapter->build(); return $run(\'' . self::ISSUES . '\');');

        self::assertSame([
            'testSuppressedWarning' => 'pass',
            'testPhpWarning' => 'pass',
            'testUserWarning' => 'pass',
            'testRisky' => 'pass',
            'testDeprecation' => 'warned',
            'testNotice' => 'warned',
            'testSkipped' => 'warned',
        ], self::endOutcomes($events, self::ISSUES));
    }

    /**
     * Issues PHPUnit's own issue filter drops (ignored by the test, outside a restricted <source>)
     * leave the test passing, as PHPUnit reports it, even when the configuration fails on them.
     */
    public function testIssuesPhpunitIgnoresDoNotFailATest(): void
    {
        $events = $this->scenario('phpunit.issue-filter.xml', '$adapter->build(); return $run(\'' . self::ISSUE_FILTER . '\');');

        self::assertSame([
            'testIgnoredDeprecation' => 'pass',
            'testOutsideSourceWarning' => 'pass',
        ], self::endOutcomes($events, self::ISSUE_FILTER));
    }

    /**
     * A warning suppressed with @ counts only when the configuration ignores the suppression of its kind
     * (ignoreSuppressionOfWarnings for E_USER_WARNING), as PHPUnit reports it on every major.
     */
    public function testSuppressedWarningsCountOnlyWhenTheSuppressionIsIgnored(): void
    {
        $class = 'Fixture\TestsSuppressed\SuppressedTest';

        $dropped = $this->scenario('phpunit.suppressed.xml', "\$adapter->build(); return \$run('$class');");
        $reported = $this->scenario('phpunit.suppressed-reported.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(['testSuppressedUserWarning' => 'pass', 'testSuppressedPhpWarning' => 'pass'], self::endOutcomes($dropped, $class));
        self::assertSame(['testSuppressedUserWarning' => 'warned', 'testSuppressedPhpWarning' => 'pass'], self::endOutcomes($reported, $class));
    }

    /**
     * A deprecation suppressed with @ counts only under ignoreSuppressionOfDeprecations, as PHPUnit reports it on
     * every major.
     */
    public function testSuppressedDeprecationCountsOnlyWhenTheSuppressionIsIgnored(): void
    {
        $class = 'Fixture\TestsSuppressedDeprecation\SuppressedDeprecationTest';

        $dropped = $this->scenario('phpunit.suppressed-deprecation.xml', "\$adapter->build(); return \$run('$class');");
        $reported = $this->scenario('phpunit.suppressed-deprecation-reported.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(['testSuppressedDeprecation' => 'pass'], self::endOutcomes($dropped, $class));
        self::assertSame(['testSuppressedDeprecation' => 'warned'], self::endOutcomes($reported, $class));
    }

    /**
     * With restrictDeprecations PHPUnit 10.5 and 11.5 count only deprecations raised inside <source>; PHPUnit 12 no
     * longer has the setting and counts both, as each reports for this fixture.
     */
    public function testRestrictDeprecationsCountsAsPhpunitCountsIt(): void
    {
        $class = 'Fixture\TestsRestrictDeprecations\RestrictDeprecationsTest';

        $events = $this->scenario('phpunit.restrict-deprecations.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(
            ['testDeprecationOutsideTheSource' => FixturePhpunit::major() >= 12 ? 'warned' : 'pass', 'testDeprecationInsideTheSource' => 'warned'],
            self::endOutcomes($events, $class),
        );
    }

    /** An issue listed in the <source baseline="…"> file never counts, as PHPUnit reports OK for it. */
    public function testIssuesInTheBaselineDoNotFailATest(): void
    {
        $events = $this->scenario('phpunit.baseline.xml', '$adapter->build(); return $run(\'' . self::BASELINE . '\');');

        self::assertSame(['testDeprecationInTheBaseline' => 'pass'], self::endOutcomes($events, self::BASELINE));
    }

    /**
     * PHPUnit 12 collects deprecations raised while it builds the suite: one raised while a test file is loaded
     * counts for every test, one raised by a data provider for the tests it provides. PHPUnit 11 counts neither.
     * Each major reports exactly this for these fixtures (see the comments in their configurations); PHPUnit 13 keeps
     * the deprecation raised while the test file is loaded as one of the run, outside of tests. What PHPUnit 10.5 and
     * 11.5 do not collect is left to PHP, which logs it (on stderr with php.ini-production), as in their own run.
     */
    public function testDeprecationsWhileTheSuiteIsBuiltCountAsPhpunitCountsThem(): void
    {
        $collected = FixturePhpunit::major() >= 12;
        $fixtures = dirname(__DIR__) . '/fixtures/project';

        $load = 'Fixture\TestsBuildDeprecationLoad\LoadDeprecationTest';
        if (FixturePhpunit::major() >= 13) {
            // PHPUnit 13 counts it for no test but as a deprecation of the run, which fails it.
            self::assertSame(
                'BaselineFailed: Baseline tests failed: Deprecation triggered outside of tests: deprecated while the test file is loaded ('
                    . dirname(__DIR__) . '/fixtures/project/tests-build-deprecation-load/LoadDeprecationTest.php:10)',
                $this->scenario('phpunit.build-deprecation-load.xml', self::BUILD_FAILURE),
            );
        } else {
            $events = $this->scenario('phpunit.build-deprecation-load.xml', "\$adapter->build(); return \$run('$load');");
            self::assertSame(
                ['testFirst' => $collected ? 'warned' : 'pass', 'testSecond' => $collected ? 'warned' : 'pass'],
                self::endOutcomes($events, $load),
            );
            self::assertSame(
                $collected ? [] : ["PHP Deprecated:  deprecated while the test file is loaded in $fixtures/tests-build-deprecation-load/LoadDeprecationTest.php on line 10"],
                $this->phpLog,
            );

            // Also when the test runs alone, as in a child that runs one mutant's tests.
            $events = $this->scenario('phpunit.build-deprecation-load.xml', "\$adapter->build(); return \$run('$load', ['$load::testSecond']);");
            self::assertSame(['testSecond' => $collected ? 'warned' : 'pass'], self::endOutcomes($events, $load));
        }

        $provider = 'Fixture\TestsBuildDeprecationProvider\ProviderDeprecationTest';
        $events = $this->scenario('phpunit.build-deprecation-provider.xml', "\$adapter->build(); return \$run('$provider');");
        self::assertSame(
            ['testWithProvider with data set "one"' => $collected ? 'warned' : 'pass', 'testWithoutProvider' => 'pass'],
            self::endOutcomes($events, $provider),
        );
        self::assertSame(
            $collected ? [] : ["PHP Deprecated:  deprecated in a data provider in $fixtures/tests-build-deprecation-provider/ProviderDeprecationTest.php on line 15"],
            $this->phpLog,
        );
    }

    /** A baseline PHPUnit cannot read makes it warn, which fails every run of the suite, as the baseline run must too. */
    public function testUnreadableBaselineFailsAsPhpunitsRunDoes(): void
    {
        $message = $this->scenario('phpunit.baseline-missing.xml', self::BUILD_FAILURE);

        self::assertStringContainsString('Baseline tests failed', $message);
        self::assertStringContainsString('Cannot read baseline', $message);
    }

    /**
     * With a <deprecationTrigger> PHPUnit looks past its frame, which here makes the deprecation a direct one, which
     * the configuration ignores (ignoreDirectDeprecations).
     */
    public function testDeprecationTriggersAreHonoured(): void
    {
        // Deprecation triggers are new in PHPUnit 11; PHPUnit 10.5 rejects the configuration (a runner warning, exit 1).
        FixturePhpunit::requireMajor($this, 11, 12, 13);
        $events = $this->scenario('phpunit.deprecation-trigger.xml', '$adapter->build(); return $run(\'' . self::TRIGGER . '\');');

        self::assertSame(['testDeprecationThroughATrigger' => 'pass'], self::endOutcomes($events, self::TRIGGER));
    }

    /** An undeclared deprecation trigger makes PHPUnit warn, which fails every run of the suite. */
    public function testUndeclaredDeprecationTriggerFailsAsPhpunitsRunDoes(): void
    {
        // PHPUnit 10.5 knows no deprecation triggers and warns about the element instead, see ForkRunnerTest.
        FixturePhpunit::requireMajor($this, 11, 12, 13);
        $message = $this->scenario('phpunit.deprecation-trigger-undeclared.xml', self::BUILD_FAILURE);

        self::assertStringContainsString('Baseline tests failed', $message);
        self::assertStringContainsString('Fixture\TestsDeprecationTrigger\undeclared cannot be configured as a deprecation trigger', $message);
    }

    /**
     * A suite of PHPT tests only, which take no part in mutation testing, fails as PHPUnit's run does when PHPUnit warns
     * about its configuration.
     */
    public function testPhpunitWarningsAboutTheConfigurationFailASuiteOfExcludedTests(): void
    {
        foreach ([
            // PHPUnit 10.5 has no deprecation triggers: the element fails the validation of the configuration.
            'phpunit.unsupported-trigger.xml' => FixturePhpunit::major() === 10
                ? "Element 'deprecationTrigger': This element is not expected."
                : 'Function Fixture\TestsDeprecationTrigger\undeclared cannot be configured as a deprecation trigger',
            'phpunit.unsupported-baseline.xml' => 'baseline-missing.xml',
        ] as $config => $warning) {
            $message = $this->scenario($config, self::BUILD_FAILURE);

            self::assertStringStartsWith('BaselineFailed: Baseline tests failed: PHPUnit test runner warning: ', $message, $config);
            self::assertStringContainsString($warning, $message, $config);
        }
    }

    /** With failOnPhpunitWarning="false" PHPUnit's warnings about the configuration do not fail its run, nor ours. */
    public function testPhpunitWarningsAboutTheConfigurationAreIgnoredWhenTheyDoNotFailTheRun(): void
    {
        $events = $this->scenario('phpunit.phpunit-warnings-off.xml', '$adapter->build(); return $run(\'' . self::TRIGGER . '\');');

        self::assertSame(['testDeprecationThroughATrigger' => 'pass'], self::endOutcomes($events, self::TRIGGER));
    }

    /**
     * PHPUnit's own test runner warnings (here a configuration that fails schema validation, a test class without
     * tests) fail every run of the suite, so they fail the baseline, on every major.
     */
    public function testPhpunitRunnerWarningsFailAsPhpunitsRunDoes(): void
    {
        foreach ([
            'phpunit.runner-warning-unknown-attribute.xml' => "the XML configuration file did not pass validation:\n  Line 8:\n  - Element 'phpunit', attribute 'strainUnknownAttribute'",
            'phpunit.runner-warning-no-tests.xml' => 'No tests found in class "Fixture\\TestsRunnerWarningNoTests\\NoTestsTest".',
        ] as $config => $warning) {
            $message = $this->scenario($config, self::BUILD_FAILURE);

            self::assertStringStartsWith('BaselineFailed: Baseline tests failed: PHPUnit test runner warning: ', $message, $config);
            self::assertStringContainsString($warning, $message, $config);
        }
    }

    /** With failOnPhpunitWarning="false" PHPUnit's runner warnings do not fail its run, nor ours. */
    public function testPhpunitRunnerWarningsAreIgnoredWhenTheyDoNotFailTheRun(): void
    {
        $class = 'Fixture\TestsRunnerWarning\PassingTest';

        [$tests, $events] = $this->scenario('phpunit.runner-warnings-off.xml', "return [\$adapter->build(), \$run('$class')];");

        self::assertSame(["$class::testPasses"], $tests[$class]);
        self::assertSame(['testPasses' => 'pass'], self::endOutcomes($events, $class));
    }

    /**
     * A test runner deprecation (a configuration valid against the deprecated 10.5 schema only) fails PHPUnit's run
     * when it fails on PHPUnit deprecations, and so the baseline; PHPUnit 10.5 itself finds that configuration valid.
     */
    public function testPhpunitRunnerDeprecationsFailWhenTheConfigurationFailsOnThem(): void
    {
        $failing = $this->scenario('phpunit.runner-deprecation.xml', self::BUILD_FAILURE);
        $passing = $this->scenario('phpunit.runner-deprecation-off.xml', self::BUILD_FAILURE);

        self::assertSame(
            FixturePhpunit::major() >= 11
                ? 'BaselineFailed: Baseline tests failed: PHPUnit test runner deprecation: Your XML configuration validates'
                    . ' against a deprecated schema. Migrate your XML configuration using "--migrate-configuration"!'
                : 'built',
            $failing,
        );
        self::assertSame('built', $passing);
    }

    /**
     * A test runner issue PHPUnit emits while the tests run (PHPUnit 11.5: expects() on a test stub in tearDownAfterClass())
     * is reported by runnerIssues() once, and a later build() does not fail on it. PHPUnit 10.5 emits nothing there
     * and PHPUnit 12 and 13 have no expects() on stubs, so the fixture means something on 11 only.
     */
    public function testRunnerIssuesWhileTheTestsRunAreReportedOnce(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $class = 'Fixture\TestsRunnerDeprecationAtRun\StubExpectationAlwaysTest';

        [$beforeRun, $afterRun, $secondBuild, $afterSecondBuild] = $this->scenario('phpunit.runner-deprecation-at-run.xml', <<<PHP
            \$adapter->build();
            \$beforeRun = \$adapter->runnerIssues();
            \$run('$class');
            \$afterRun = \$adapter->runnerIssues();
            \$secondBuild = count(\$adapter->build());
            return [\$beforeRun, \$afterRun, \$secondBuild, \$adapter->runnerIssues()];
            PHP);

        self::assertSame([], $beforeRun);
        self::assertCount(1, $afterRun);
        self::assertStringStartsWith('PHPUnit test runner deprecation: Expectations configured on test doubles that are created as test stubs', $afterRun[0]);
        self::assertSame(1, $secondBuild);
        self::assertSame([], $afterSecondBuild);
    }

    /** A PHPUnit notice (PHPUnit 12) fails the test only when the configuration fails on PHPUnit notices, as PHPUnit's run. */
    public function testPhpunitNoticesFailATestWhenTheConfigurationFailsOnThem(): void
    {
        FixturePhpunit::requireMajor($this, 12, 13);
        $class = 'Fixture\TestsPhpunitNotice\PhpunitNoticeTest';

        $on = $this->scenario('phpunit.phpunit-notice-on.xml', "\$adapter->build(); return \$run('$class');");
        $off = $this->scenario('phpunit.phpunit-notice-off.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(['testMockWithoutExpectations' => 'warned', 'testWithoutNotice' => 'pass'], self::endOutcomes($on, $class));
        self::assertSame(['testMockWithoutExpectations' => 'pass', 'testWithoutNotice' => 'pass'], self::endOutcomes($off, $class));
    }

    /** A PHPUnit warning the test ignores with #[IgnorePhpunitWarnings] (PHPUnit 12) does not fail it, as in PHPUnit's run. */
    public function testPhpunitWarningsIgnoredByTheTestDoNotFailIt(): void
    {
        FixturePhpunit::requireMajor($this, 12, 13);
        $class = 'Fixture\TestsIgnorePhpunitWarnings\IgnorePhpunitWarningsTest';

        $events = $this->scenario('phpunit.ignore-phpunit-warnings.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(['testIgnoresItsPhpunitWarning' => 'pass', 'testKeepsItsPhpunitWarning' => 'warned'], self::endOutcomes($events, $class));
    }

    /**
     * PHPUnit 12 loads the bootstrap of each selected <testsuite bootstrap="…"> after the main one, and none
     * when there is no main bootstrap; so does the adapter.
     */
    public function testTestSuiteBootstrapsAreLoadedAsPhpunitLoadsThem(): void
    {
        FixturePhpunit::requireMajor($this, 12, 13);
        $class = 'Fixture\TestsSuiteBootstrap\SuiteBootstrapATest';

        $withMain = $this->scenario('phpunit.suite-bootstrap.xml', "return [\$adapter->build(), \$run('$class')];");
        $withoutMain = $this->scenario('phpunit.suite-bootstrap-without-main.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame([$class => ["$class::testBootstrapsRanInOrder"]], $withMain[0]);
        self::assertSame(['testBootstrapsRanInOrder' => 'pass'], self::endOutcomes($withMain[1], $class));
        self::assertSame(['testBootstrapsRanInOrder' => 'fail'], self::endOutcomes($withoutMain, $class));
    }

    /**
     * #[RunClassInSeparateProcess] makes PHPUnit 10.5 to 12 run the class in a child process, which only PHPUnit's own
     * runner provides: its tests are fallback tests. PHPUnit 13 removed the attribute and runs the class in its process:
     * built and run.
     */
    public function testRunClassInSeparateProcessMakesFallbackTestsWherePhpunitIsolatesTheClass(): void
    {
        $id = 'Fixture\TestsUnsupported\IsolatedClassTest::testAdd';

        $result = $this->scenario('phpunit.isolated-class.xml', self::CLASSIFY);

        if (FixturePhpunit::major() >= 13) {
            self::assertSame([], $result['fallback']);
            self::assertSame([$id => 'pass'], $result['ran']);
        } else {
            self::assertSame([$id => 'process isolation'], $result['fallback']);
            self::assertSame([], $result['build']);
            self::assertSame([], $result['ran']);
        }
    }

    /**
     * Tests PHPUnit runs in a process of its own (#[RunInSeparateProcess], #[RunTestsInSeparateProcesses],
     * processIsolation="true") are fallback tests: build() leaves them out, so the shared process never runs them, and a
     * class with none left is not built at all. The other tests of their class run as before.
     *
     * @return iterable<string, array{string, array<string, list<string>>, array<string, string>}>
     */
    public static function isolatedSuites(): iterable
    {
        $method = 'Fixture\TestsIsolation\MethodIsolationTest';
        $class = 'Fixture\TestsIsolation\ClassIsolationTest';
        $suite = 'Fixture\TestsIsolation\SuiteIsolationTest';

        yield 'RunInSeparateProcess' => [
            'phpunit.isolation-method.xml',
            [$method => ["$method::testMax"]],
            ["$method::testAddInItsOwnProcess" => 'process isolation'],
        ];
        yield 'RunTestsInSeparateProcesses' => [
            'phpunit.isolation-class.xml',
            [],
            [
                "$class::testAdd" => 'process isolation',
                "$class::testMax with data set #0" => 'process isolation',
                "$class::testMax with data set \"second is larger\"" => 'process isolation',
            ],
        ];
        yield 'processIsolation' => [
            'phpunit.isolation-suite.xml',
            [],
            ["$suite::testAdd" => 'process isolation', "$suite::testMax" => 'process isolation'],
        ];
    }

    /**
     * @param array<string, list<string>> $build
     * @param array<string, string> $fallback
     */
    #[DataProvider('isolatedSuites')]
    public function testIsolatedTestsAreFallbackTestsTheSharedProcessDoesNotRun(string $config, array $build, array $fallback): void
    {
        $result = $this->scenario($config, self::CLASSIFY);

        self::assertSame($build, $result['build']);
        self::assertSame($fallback, $result['fallback']);
        self::assertSame([], $result['excluded']);
        self::assertSame(array_fill_keys(array_merge(...array_values($build)), 'pass'), $result['ran']);
    }

    /**
     * A test that depends on a fallback test is a fallback test too (in the shared process it would be skipped for its
     * missing dependency); the dependencies of every test are known, a fallback test's included.
     */
    public function testATestThatDependsOnAFallbackTestIsAFallbackTest(): void
    {
        $record = 'Fixture\TestsFallbackRecord\RecordTest';
        $mixed = 'Fixture\TestsFallbackRecord\MixedTest';

        $result = $this->scenario('phpunit.fallback-record.xml', self::CLASSIFY);

        self::assertSame([$mixed => ["$mixed::testMax"]], $result['build']);
        self::assertSame(
            [
                "$mixed::testAddAlone" => 'process isolation',
                "$mixed::testDoubleAfterAdd" => 'depends on a fallback test',
                "$mixed::testDoubleAfterMax" => 'process isolation',
                "$record::testAdd" => 'process isolation',
                "$record::testMax with data set #0" => 'process isolation',
                "$record::testMax with data set \"second is larger\"" => 'process isolation',
                "$record::testDouble" => 'process isolation',
            ],
            $result['fallback'],
        );
        self::assertSame(["$mixed::testMax" => 'pass'], $result['ran']);
        self::assertSame(
            ["$mixed::testDoubleAfterAdd" => ["$mixed::testAddAlone"], "$mixed::testDoubleAfterMax" => ["$mixed::testMax"]],
            $result['depends'],
        );
    }

    /**
     * A PHPT test takes no part in mutation testing (PHPUnit starts its process with -d auto_prepend_file=, so it cannot
     * see a mutant, see FallbackRunTest): build() leaves it out, and excludedTests() names its file with the reason.
     */
    public function testPhptTestsAreExcluded(): void
    {
        $result = $this->scenario('phpunit.fallback-phpt.xml', self::CLASSIFY);

        $add = 'Fixture\TestsFallbackPhpt\AddTest';
        self::assertSame([$add => ["$add::testAdd"]], $result['build']);
        self::assertSame([], $result['fallback']);
        self::assertSame(
            [dirname(__DIR__) . '/fixtures/project/tests-fallback/phpt/triple.phpt' => 'PHPT: runs in a process that cannot see mutants'],
            $result['excluded'],
        );
        self::assertSame(["$add::testAdd" => 'pass'], $result['ran']);
    }

    /** PHPUnit 10 and 11 read a doc-comment @depends: the dependent test run alone is skipped, as in PHPUnit. */
    public function testDocCommentDependsIsHonouredWherePhpunitReadsIt(): void
    {
        FixturePhpunit::requireMajor($this, 10, 11);
        $class = self::ANNOTATION_DEPENDS;

        [$dependencies, $alone] = $this->scenario('phpunit.annotation-depends.xml', "\$adapter->build(); return [\$adapter->dependencies(), \$run('$class', ['$class::testConsumer'])];");

        self::assertSame(["$class::testConsumer" => ["$class::testProducer"]], $dependencies);
        self::assertSame(['testConsumer' => 'skipped'], self::endOutcomes($alone, $class));
    }

    /** PHPUnit 12 ignores doc-comment annotations: the test run alone passes, as in PHPUnit. */
    public function testDocCommentDependsIsIgnoredWherePhpunitIgnoresIt(): void
    {
        FixturePhpunit::requireMajor($this, 12, 13);
        $class = self::ANNOTATION_DEPENDS;

        [$dependencies, $alone] = $this->scenario('phpunit.annotation-depends.xml', "\$adapter->build(); return [\$adapter->dependencies(), \$run('$class', ['$class::testConsumer'])];");

        self::assertSame([], $dependencies);
        self::assertSame(['testConsumer' => 'pass'], self::endOutcomes($alone, $class));
    }

    /**
     * A warning raised while a test file is loaded: PHPUnit 13 keeps it as a warning of the run, outside of tests,
     * which fails it under failOnWarning (which Infection sets); 10.5 to 12 leave it to PHP, which logs it, and count
     * nothing.
     */
    public function testWarningsWhileTheSuiteIsBuiltCountAsPhpunitCountsThem(): void
    {
        $class = 'Fixture\TestsBuildWarningLoad\LoadWarningTest';
        $file = dirname(__DIR__) . '/fixtures/project/tests-build-warning-load/LoadWarningTest.php';

        $result = $this->scenario('phpunit.build-warning-load.xml', str_replace("return 'built';", "return \$run('$class');", self::BUILD_FAILURE));

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(
                "BaselineFailed: Baseline tests failed: Warning triggered outside of tests: warning while the test file is loaded ($file:10)",
                $result,
            );
            self::assertSame([], $this->phpLog);
        } else {
            self::assertSame(['testPasses' => 'pass'], self::endOutcomes($result, $class));
            self::assertSame(["PHP Warning:  warning while the test file is loaded in $file on line 10"], $this->phpLog);
        }
    }

    /**
     * PHPUnit 13 configures deprecation triggers before it loads the test files (11 and 12 after): a trigger only a test
     * file declares is "not declared" for 13, a runner warning that fails its run; 11 and 12 honour it.
     */
    public function testDeprecationTriggerDeclaredByATestFileIsDeclaredWherePhpunitFindsIt(): void
    {
        FixturePhpunit::requireMajor($this, 11, 12, 13);

        $result = $this->scenario('phpunit.deprecation-trigger-in-test-file.xml', str_replace("return 'built';", "return \$run('" . self::TRIGGER . "');", self::BUILD_FAILURE));

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(
                'BaselineFailed: Baseline tests failed: PHPUnit test runner warning: Function Fixture\TestsDeprecationTrigger\deprecate'
                    . ' cannot be configured as a deprecation trigger because it is not declared',
                $result,
            );
        } else {
            self::assertSame(['testDeprecationThroughATrigger' => 'pass'], self::endOutcomes($result, self::TRIGGER));
        }
    }

    /** <deprecationTrigger ignoreUndefinedTriggers="true"> (PHPUnit 13) silences the warnings about undeclared triggers. */
    public function testUndefinedDeprecationTriggersAreIgnoredWhenTheConfigurationSaysSo(): void
    {
        FixturePhpunit::requireMajor($this, 13);

        self::assertSame('built', $this->scenario('phpunit.deprecation-trigger-ignore-undefined.xml', self::BUILD_FAILURE));
    }

    /**
     * PHPUnit 13 decides per trigger whether a deprecation fails the run: failOnDirectDeprecation fails it on the
     * direct one only, failOnSelfDeprecation and failOnIndirectDeprecation on the other two.
     */
    public function testDeprecationsFailATestByTheirTriggerAsPhpunit13Decides(): void
    {
        FixturePhpunit::requireMajor($this, 13);
        $class = 'Fixture\TestsDeprecationKinds\DeprecationKindsTest';

        $direct = $this->scenario('phpunit.deprecation-kinds-direct.xml', "\$adapter->build(); return \$run('$class');");
        $selfAndIndirect = $this->scenario('phpunit.deprecation-kinds-self-indirect.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(
            ['testSelfDeprecation' => 'pass', 'testDirectDeprecation' => 'warned', 'testIndirectDeprecation' => 'pass'],
            self::endOutcomes($direct, $class),
        );
        self::assertSame(
            ['testSelfDeprecation' => 'warned', 'testDirectDeprecation' => 'pass', 'testIndirectDeprecation' => 'warned'],
            self::endOutcomes($selfAndIndirect, $class),
        );
    }

    /**
     * <deprecationFilters> and <issueTriggerResolvers> (PHPUnit 13) are handed to PHPUnit's error handler as its
     * Application does: a filtered deprecation counts for nothing, and a resolver that finds no trigger makes a direct
     * deprecation one of unknown trigger, which failOnDirectDeprecation does not fail on.
     */
    public function testDeprecationFiltersAndIssueTriggerResolversAreHonoured(): void
    {
        FixturePhpunit::requireMajor($this, 13);
        $filter = 'Fixture\TestsDeprecationFilter\DeprecationFilterTest';
        $kinds = 'Fixture\TestsDeprecationKinds\DeprecationKindsTest';

        $filtered = $this->scenario('phpunit.deprecation-filter.xml', "\$adapter->build(); return \$run('$filter');");
        $resolved = $this->scenario('phpunit.issue-trigger-resolver.xml', "\$adapter->build(); return \$run('$kinds');");

        self::assertSame(['testKnownDeprecation' => 'pass', 'testOtherDeprecation' => 'warned'], self::endOutcomes($filtered, $filter));
        self::assertSame(
            ['testSelfDeprecation' => 'pass', 'testDirectDeprecation' => 'pass', 'testIndirectDeprecation' => 'pass'],
            self::endOutcomes($resolved, $kinds),
        );
    }

    /**
     * Project code the adapter runs to configure deprecation filters and issue trigger resolvers (autoloading the
     * class, its constructor) prints nothing to the worker's output; the scenario fails on any output.
     */
    public function testDeprecationFiltersAndIssueTriggerResolversPrintNothing(): void
    {
        FixturePhpunit::requireMajor($this, 13);
        $filter = 'Fixture\TestsDeprecationFilter\DeprecationFilterTest';

        $events = $this->scenario('phpunit.deprecation-filter-echo.xml', "\$adapter->build(); return \$run('$filter');");

        self::assertSame(['testKnownDeprecation' => 'warned', 'testOtherDeprecation' => 'warned'], self::endOutcomes($events, $filter));
    }

    /** A deprecation filter or issue trigger resolver PHPUnit 13 cannot use is a runner warning, as in PHPUnit. */
    public function testUnusableDeprecationFiltersAndIssueTriggerResolversFailAsPhpunitsRunDoes(): void
    {
        FixturePhpunit::requireMajor($this, 13);

        self::assertSame(
            'BaselineFailed: Baseline tests failed: '
                . 'PHPUnit test runner warning: Class Fixture\NotAFilter cannot be used as an issue trigger resolver because it does not implement PHPUnit\Runner\IssueTriggerResolver\Resolver; '
                . 'PHPUnit test runner warning: Class Fixture\Missing cannot be used as an issue trigger resolver because it does not exist; '
                . 'PHPUnit test runner warning: Class Fixture\Missing cannot be used as a deprecation filter because it does not exist; '
                . 'PHPUnit test runner warning: Class Fixture\NotAFilter cannot be used as a deprecation filter because it does not implement PHPUnit\Runner\DeprecationFilter',
            $this->scenario('phpunit.deprecation-filter-invalid.xml', self::BUILD_FAILURE),
        );
    }

    /**
     * The runner warnings PHPUnit 13 emits about settings the adapter has no use for (ordering by defects without a
     * test run history, a test index without a cache directory, the PHP configuration check) fail its run, and the baseline.
     */
    public function testPhpunit13WarningsAboutTheConfigurationFailAsPhpunitsRunDoes(): void
    {
        FixturePhpunit::requireMajor($this, 13);

        foreach ([
            'phpunit.order-defects-without-history.xml' => 'Tests cannot be ordered by defects because recording of the test run history is disabled',
            'phpunit.test-index-without-cache-directory.xml' => 'Cannot cache the test index because no cache directory is configured',
            // Which settings are off depends on the PHP that runs the tests; the scenario's memory_limit always is.
            'phpunit.php-development-check.xml' => 'PHP is not configured for development: ',
        ] as $config => $warning) {
            self::assertStringStartsWith(
                "BaselineFailed: Baseline tests failed: PHPUnit test runner warning: $warning",
                $this->scenario($config, self::BUILD_FAILURE),
                $config,
            );
        }
    }

    /**
     * PHPUnit 13's runner warnings about the configuration are reported in the order PHPUnit 13 emits them. It warns once
     * per PHP setting that is not one for development, so how many there are depends on the PHP that runs the tests
     * (the pinned memory_limit alone with no php.ini; display_errors, error_reporting, zend.assertions and more with php.ini-production).
     */
    public function testPhpunit13WarningsAboutTheConfigurationComeInPhpunitsOrder(): void
    {
        FixturePhpunit::requireMajor($this, 13);

        $message = $this->scenario('phpunit.warnings-order.xml', self::BUILD_FAILURE);

        self::assertMatchesRegularExpression(
            '/^BaselineFailed: Baseline tests failed: '
                . 'PHPUnit test runner warning: Tests cannot be ordered by defects because recording of the test run history is disabled; '
                . 'PHPUnit test runner warning: Cannot read baseline \S+baseline-missing\.xml, file does not exist; '
                . '(?:PHPUnit test runner warning: PHP is not configured for development: [^;]+; )+'
                . 'PHPUnit test runner warning: Function Fixture\\\\TestsDeprecationTrigger\\\\undeclared cannot be configured as a deprecation trigger because it is not declared; '
                . 'PHPUnit test runner warning: Cannot cache the test index because no cache directory is configured$/',
            $message,
        );
    }

    /**
     * <phpunit timeout="…">: no major has the attribute (PHPUnit 13's time limit for the run is the --timeout option,
     * which php-strain never passes); like any unknown attribute it fails schema validation, a runner warning that
     * fails PHPUnit's run and the baseline.
     */
    public function testTimeoutAttributeFailsValidationAsInPhpunit(): void
    {
        $message = $this->scenario('phpunit.timeout.xml', self::BUILD_FAILURE);

        self::assertStringStartsWith('BaselineFailed: Baseline tests failed: PHPUnit test runner warning: ', $message);
        self::assertStringContainsString("Element 'phpunit', attribute 'timeout': The attribute 'timeout' is not allowed.", $message);
    }

    /**
     * #[Repeat] and #[Retry] (PHPUnit 13) run a test more than once and decide by all its runs, which the adapter's
     * one outcome per test cannot follow: fallback tests, with the attribute as the reason. Older majors ignore the
     * unknown attributes and run the test once, as the adapter then does (the retried test fails on its only attempt).
     */
    public function testRepeatAndRetryMakeFallbackTestsWherePhpunitHasThem(): void
    {
        $repeat = 'Fixture\TestsRepeat\RepeatTest';
        $retry = 'Fixture\TestsRetry\RetryTest';

        $repeated = $this->scenario('phpunit.repeat.xml', self::CLASSIFY);
        $retried = $this->scenario('phpunit.retry.xml', self::CLASSIFY);

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(["$repeat::testRepeated" => '#[Repeat]'], $repeated['fallback']);
            self::assertSame([$repeat => ["$repeat::testOnce"]], $repeated['build']);
            self::assertSame(["$repeat::testOnce" => 'pass'], $repeated['ran']);
            self::assertSame(["$retry::testPassesOnTheSecondAttempt" => '#[Retry]'], $retried['fallback']);
            self::assertSame([], $retried['build']);
        } else {
            self::assertSame([], $repeated['fallback']);
            self::assertSame(["$repeat::testRepeated" => 'pass', "$repeat::testOnce" => 'pass'], $repeated['ran']);
            self::assertSame([], $retried['fallback']);
            self::assertSame(["$retry::testPassesOnTheSecondAttempt" => 'fail'], $retried['ran']);
        }
    }

    /**
     * executionOrder="random": the tests start in the order PHPUnit itself runs them with the same seed. PHPUnit takes
     * the time as the seed unless one is given on the command line, so the test reads the adapter's and runs PHPUnit
     * with it. For seed 1234 PHPUnit 10.5, 11.5, 12.5 and 13.5 all run RandomATest::testThird, testFourth,
     * testWithData#three, #two, #one, testDependsOnTheFourth, testSixth, testFirst, then RandomBTest::testThird,
     * testFirst, testWithData#three, #two, #one, testSixth, testFourth, testDependsOnTheFourth.
     */
    public function testRandomOrderIsPhpunitsOrderForTheSameSeed(): void
    {
        [$seed, $order] = $this->scenario('phpunit.order-random.xml', self::RUN_ALL . 'return [\PHPUnit\TextUI\Configuration\Registry::get()->randomOrderSeed(), $order];');

        self::assertSame(
            self::phpunitOrder('phpunit.order-random.xml', [FixturePhpunit::major() >= 13 ? '--random-seed' : '--random-order-seed', (string) $seed]),
            $order,
        );
    }

    /**
     * A seed given to boot() (the recording's, in the mutation run) is the random order's seed: the tests start in
     * PHPUnit's order for that seed (for 1234 the one phpunit.order-random.xml names), randomSeed() returns it, and
     * PHPUnit raises no test runner issue about it (12 warns about --random-order-seed without --order-by=random, so
     * 10.5 to 12 do not get it on the command line). A configuration that is not random has no seed.
     */
    public function testGivenRandomSeedIsTheSeedOfTheOrder(): void
    {
        $body = self::RUN_ALL . 'return [$adapter->randomSeed(), $order, $adapter->runnerIssues()];';
        [$seed, $order, $issues] = $this->scenario('phpunit.order-random.xml', $body, randomSeed: 1234);

        self::assertSame(1234, $seed);
        self::assertSame(
            self::phpunitOrder('phpunit.order-random.xml', [FixturePhpunit::major() >= 13 ? '--random-seed' : '--random-order-seed', '1234']),
            $order,
        );
        self::assertSame([], $issues);
        self::assertNull($this->scenario('phpunit.xml', 'return $adapter->randomSeed();'));
    }

    /**
     * PHPUnit 13's orders that need no seed: by size (small RandomBTest first), and by duration with defects first,
     * which need a test run history the adapter does not have: it orders as PHPUnit does without one (on a project's
     * first run), which is the declared order (PHPUnit 13.5: RandomATest::testFirst, testWithData#one, #two, #three,
     * testThird, testFourth, testDependsOnTheFourth, testSixth, then RandomBTest in the same order).
     */
    public function testOrdersByPhpunit13AreItsOrdersWithoutATestRunHistory(): void
    {
        FixturePhpunit::requireMajor($this, 13);

        foreach (['phpunit.order-size.xml', 'phpunit.order-history.xml'] as $config) {
            $order = $this->scenario($config, self::RUN_ALL . 'return $order;');

            self::assertSame(self::phpunitOrder($config, []), $order, $config);
        }
    }

    /**
     * A project error handler installed by the bootstrap. PHPUnit 10.5 to 12 then install none of their own, so a
     * warning the project handler leaves to PHP is no issue; PHPUnit 13 installs its handler on top, forwards to the
     * project's first and records the warning. The warning the project handler turns into an exception is the test's
     * on every major. The adapter runs PHPUnit's own handler, so it follows each major. PHP logs the warning left to it,
     * which PHPUnit 12 captures as the test's output (it points error_log elsewhere while a test runs).
     */
    public function testProjectErrorHandlerIsChainedAsPhpunitChainsIt(): void
    {
        $class = 'Fixture\TestsErrorHandler\ErrorHandlerTest';

        $events = $this->scenario('phpunit.error-handler.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(
            ['testMarkedWarningBecomesAnException' => 'pass', 'testOtherWarningIsLeftToPhp' => FixturePhpunit::major() >= 13 ? 'warned' : 'pass'],
            self::endOutcomes($events, $class),
        );
        self::assertSame(
            FixturePhpunit::major() >= 12 ? [] : [
                'PHP Warning:  a warning the project handler leaves alone in ' . dirname(__DIR__) . '/fixtures/project/tests-error-handler/ErrorHandlerTest.php on line 22',
            ],
            $this->phpLog,
        );
    }

    /**
     * A PHPUnit error while the suite is built (a data provider that throws, or one that does not exist) fails
     * PHPUnit's run on every major (exit 2), so it fails the baseline, naming the test and PHPUnit's text.
     */
    public function testPhpunitErrorsWhileTheSuiteIsBuiltFailTheBaseline(): void
    {
        $named = FixturePhpunit::major() >= 12;
        foreach ([
            'phpunit.provider-throws.xml' => [
                'Fixture\TestsProviderThrows\ProviderThrowsTest', 'sums', 'the provider cannot provide',
            ],
            'phpunit.provider-missing.xml' => [
                'Fixture\TestsProviderMissing\ProviderMissingTest', 'missingProvider',
                'Method Fixture\TestsProviderMissing\ProviderMissingTest::missingProvider() does not exist',
            ],
        ] as $config => [$class, $provider, $why]) {
            self::assertSame(
                "BaselineFailed: Baseline tests failed: PHPUnit error in $class::testAddsFromTheProvider: The data provider "
                    . ($named ? "$class::$provider " : '') . "specified for $class::testAddsFromTheProvider is invalid\n$why",
                $this->scenario($config, self::BUILD_FAILURE),
                $config,
            );
        }
    }

    /** Each build() reports the PHPUnit errors raised while it built the suite, and only those. */
    public function testPhpunitErrorsWhileTheSuiteIsBuiltAreReportedOncePerBuild(): void
    {
        $result = $this->scenario('phpunit.provider-throws.xml', <<<'PHP'
            $messages = [];
            foreach ([1, 2] as $build) {
                try {
                    $adapter->build();
                    $messages[] = 'built';
                } catch (\Strain\Runtime\BaselineFailed $e) {
                    $messages[] = substr_count($e->getMessage(), 'PHPUnit error in ');
                }
            }
            $messages[] = $adapter->runnerIssues();
            return $messages;
            PHP);

        self::assertSame([1, 1, []], $result);
    }

    /** An empty test suite fails PHPUnit's run, and the baseline, when failOnEmptyTestSuite is set; otherwise nothing. */
    public function testEmptyTestSuiteFailsWhereTheConfigurationFailsOnIt(): void
    {
        self::assertSame([], $this->scenario('phpunit.empty.xml', 'return $adapter->build();'));
        self::assertSame(
            'BaselineFailed: Baseline tests failed: No tests executed! (the configuration fails on an empty test suite)',
            $this->scenario('phpunit.empty-fails.xml', self::BUILD_FAILURE),
        );
    }

    /**
     * PHPUnit 13 does not start a run whose configured cache directory cannot be created or written to (exit 2),
     * whatever it would write there; 10.5 to 12 do not check it.
     */
    public function testUnusableCacheDirectoryFailsWherePhpunitChecksIt(): void
    {
        $result = $this->scenario('phpunit.cache-directory-unusable.xml', self::BUILD_FAILURE);

        self::assertSame(
            FixturePhpunit::major() >= 13
                ? 'BaselineFailed: Baseline tests failed: Cache directory "' . dirname(__DIR__) . '/fixtures/project/bootstrap.php/cache" cannot be created'
                : 'built',
            $result,
        );
    }

    /** #[Repeat] and #[Retry] on a test with a data provider make each data set a fallback test on PHPUnit 13. */
    public function testRepeatAndRetryOnDataProviderTestsMakeFallbackTestsWherePhpunitHasThem(): void
    {
        $class = 'Fixture\TestsRepeatProvider\RepeatProviderTest';
        $ids = ["$class::testRepeated with data set \"one\"", "$class::testRepeated with data set \"two\"", "$class::testRetried with data set \"one\"", "$class::testRetried with data set \"two\""];

        $result = $this->scenario('phpunit.repeat-provider.xml', self::CLASSIFY);

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(array_combine($ids, ['#[Repeat]', '#[Repeat]', '#[Retry]', '#[Retry]']), $result['fallback']);
            self::assertSame([], $result['build']);
        } else {
            self::assertSame([], $result['fallback']);
            self::assertSame(array_fill_keys($ids, 'pass'), $result['ran']);
        }
    }

    /**
     * A notice and a PHP warning raised while a test file is loaded: PHPUnit 13 keeps them as issues of the run,
     * outside of tests, which fail it under failOnNotice and failOnWarning; 10.5 to 12 leave them to PHP, which logs them.
     */
    public function testNoticesAndPhpWarningsWhileTheSuiteIsBuiltCountAsPhpunitCountsThem(): void
    {
        $class = 'Fixture\TestsBuildIssuesLoad\LoadIssuesTest';
        $file = dirname(__DIR__) . '/fixtures/project/tests-build-issues-load/LoadIssuesTest.php';

        $result = $this->scenario('phpunit.build-issues-load.xml', str_replace("return 'built';", "return \$run('$class');", self::BUILD_FAILURE));

        if (FixturePhpunit::major() >= 13) {
            self::assertSame(
                "BaselineFailed: Baseline tests failed: PHP warning triggered outside of tests: Undefined array key \"missing\" ($file:11); "
                    . "Notice triggered outside of tests: notice while the test file is loaded ($file:10)",
                $result,
            );
            self::assertSame([], $this->phpLog);
        } else {
            self::assertSame(['testPasses' => 'pass'], self::endOutcomes($result, $class));
            self::assertSame(
                ["PHP Notice:  notice while the test file is loaded in $file on line 10", "PHP Warning:  Undefined array key \"missing\" in $file on line 11"],
                $this->phpLog,
            );
        }
    }

    /** <phpunit diffContext="…"> (PHPUnit 13) sets the context lines of a failed comparison's diff, as PHPUnit does. */
    public function testDiffContextIsHonoured(): void
    {
        FixturePhpunit::requireMajor($this, 13);
        $class = 'Fixture\TestsDiffContext\DiffContextTest';

        $events = $this->scenario('phpunit.diff-context.xml', "\$adapter->build(); return \$run('$class');");

        self::assertSame(['testDiffShowsOneLineOfContext' => 'pass'], self::endOutcomes($events, $class));
    }

    /** The version is checked before any other PHPUnit class is touched, so a project on another major gets a clear refusal. */
    public function testUnsupportedPhpunitMajorIsRefusedAtBoot(): void
    {
        foreach (['9.6.0' => self::PHPUNIT_9_AUTOLOAD, '14.0.1' => self::PHPUNIT_14_AUTOLOAD, '5.7.27' => self::PHPUNIT_5_AUTOLOAD] as $version => $autoload) {
            $message = $this->scenario('phpunit.xml', 'return "booted";', $autoload);

            self::assertSame("PHPUnit $version is not supported; php-strain supports PHPUnit 10.5, 11.5, 12, 13.5.", $message, $version);
        }
    }

    /**
     * Of PHPUnit 10, 11 and 13 only the last minor is supported (13.0 to 13.4 lack what the adapter uses of 13.5,
     * RandomNumberGeneratorSeeder and the deprecation triggers' FailurePolicy among them); an earlier one is
     * refused, naming the minimum.
     */
    public function testPhpunitMinorBelowTheMinimumIsRefusedAtBoot(): void
    {
        foreach (['10.4.2', '10.0.0', '11.4.4', '13.4.3', '13.0.0'] as $version) {
            $message = $this->scenario('phpunit.xml', 'return "booted";', sprintf(self::PHPUNIT_MINOR_AUTOLOAD, $version));

            self::assertSame("PHPUnit $version is not supported; php-strain supports PHPUnit 10.5, 11.5, 12, 13.5.", $message, $version);
        }
    }

    public function testMissingPhpunitIsRefusedAtBoot(): void
    {
        $message = $this->scenario('phpunit.xml', 'return "booted";', '<?php');

        self::assertSame('PHPUnit is not installed in the project; php-strain needs PHPUnit 10.5, 11.5, 12, 13.5.', $message);
    }

    public function testFailingClassSetUpFailsEverySelectedTest(): void
    {
        [$events, $ok] = $this->scenario('phpunit.outcomes.xml', '$adapter->build(); return [$run(\'' . self::BROKEN . '\'), $ok];');

        self::assertSame([
            ['start', self::BROKEN . '::testNeverReached'],
            ['end', self::BROKEN . '::testNeverReached', 'fail'],
        ], $events);
        self::assertFalse($ok);
    }

    public function testFailingClassTearDownKeepsTestOutcomesButReturnsFalse(): void
    {
        $b = self::BROKEN_TEARDOWN;
        [$events, $ok] = $this->scenario('phpunit.outcomes.xml', "\$adapter->build(); return [\$run('$b'), \$ok];");

        self::assertSame([
            ['start', "$b::testFirst"], ['end', "$b::testFirst", 'pass'],
            ['start', "$b::testSecond"], ['end', "$b::testSecond", 'pass'],
        ], $events);
        self::assertFalse($ok);
    }

    public function testGreenClassReturnsTrue(): void
    {
        $h = self::HOOKS;
        [$events, $ok] = $this->scenario('phpunit.xml', "\$adapter->build(); return [\$run('$h'), \$ok];");

        self::assertCount(4, $events);
        self::assertTrue($ok);
    }

    public function testErrorInSetUpFailsOnlyThatTest(): void
    {
        $s = self::SETUP_ERROR;
        $events = $this->scenario('phpunit.outcomes.xml', "\$adapter->build(); return \$run('$s');");

        self::assertSame([
            ['start', "$s::testWithBrokenSetUp"], ['end', "$s::testWithBrokenSetUp", 'fail'],
            ['start', "$s::testAfterBrokenSetUp"], ['end', "$s::testAfterBrokenSetUp", 'pass'],
        ], $events);
    }

    public function testEmptyOnlyRunsNothing(): void
    {
        $h = self::HOOKS;
        $result = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            return [\$run('$h', []), \$ok, \\$h::\$setUpBeforeClassCalls];
            PHP);

        self::assertSame([[], true, 0], $result);
    }

    public function testClassLevelHooksRunOncePerRunClass(): void
    {
        $h = self::HOOKS;
        $result = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            \$events = \$run('$h', ['$h::testSecondUsesSharedFixture']);
            return [\$events, \\$h::\$setUpBeforeClassCalls, \\$h::\$tearDownAfterClassCalls];
            PHP);

        self::assertSame([
            [['start', "$h::testSecondUsesSharedFixture"], ['end', "$h::testSecondUsesSharedFixture", 'pass']],
            1,
            1,
        ], $result);
    }

    public function testOnlyNarrowsToGivenTestsAndKeepsOriginalOrder(): void
    {
        $c = self::CALC;
        $events = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            return \$run('$c', [
                '$c::testEchoingTest',
                '$c::testAddWithProvider with data set "positive"',
                '$c::testAdd',
            ]);
            PHP);

        self::assertSame([
            ['start', "$c::testAdd"],
            ['end', "$c::testAdd", 'pass'],
            ['start', "$c::testAddWithProvider with data set \"positive\""],
            ['end', "$c::testAddWithProvider with data set \"positive\"", 'pass'],
            ['start', "$c::testEchoingTest"],
            ['end', "$c::testEchoingTest", 'pass'],
        ], $events);
    }

    public function testUnknownTestInOnlyIsRejected(): void
    {
        $c = self::CALC;
        $message = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            try {
                \$run('$c', ['$c::testNope']);
            } catch (\\InvalidArgumentException \$e) {
                return \$e->getMessage();
            }
            return 'no exception';
            PHP);

        self::assertStringContainsString("$c::testNope", $message);
    }

    public function testDependenciesAreReported(): void
    {
        $d = self::DEPENDS;
        $deps = $this->scenario('phpunit.xml', '$adapter->build(); return $adapter->dependencies();');

        self::assertSame([
            "$d::testConsumer" => ["$d::testProducer"],
            "$d::testSecondConsumer" => ["$d::testProducer", "$d::testConsumer"],
        ], $deps);
    }

    public function testDependentTestRunsWhenItsDependencyIsIncluded(): void
    {
        $d = self::DEPENDS;

        $withDependency = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            return \$run('$d', ['$d::testConsumer', '$d::testProducer']);
            PHP);
        $alone = $this->scenario('phpunit.xml', <<<PHP
            \$adapter->build();
            return \$run('$d', ['$d::testConsumer']);
            PHP);

        self::assertSame([
            ['start', "$d::testProducer"], ['end', "$d::testProducer", 'pass'],
            ['start', "$d::testConsumer"], ['end', "$d::testConsumer", 'pass'],
        ], $withDependency);
        self::assertSame([
            ['start', "$d::testConsumer"], ['end', "$d::testConsumer", 'skipped'],
        ], $alone);
    }

    public function testSecondBuildGivesFreshObjects(): void
    {
        $h = self::HOOKS;
        $result = $this->scenario('phpunit.xml', <<<PHP
            \$first = \$adapter->build();
            \$firstRun = \$run('$h');
            \$second = \$adapter->build();
            \$secondRun = \$run('$h');
            return [\$first === \$second, \$firstRun === \$secondRun, \$secondRun, \\$h::\$setUpBeforeClassCalls];
            PHP);

        self::assertTrue($result[0], 'second build lists the same tests');
        self::assertTrue($result[1], 'second run reports the same outcomes');
        self::assertSame([
            ['start', "$h::testFirstUsesSharedFixture"], ['end', "$h::testFirstUsesSharedFixture", 'pass'],
            ['start', "$h::testSecondUsesSharedFixture"], ['end', "$h::testSecondUsesSharedFixture", 'pass'],
        ], $result[2]);
        self::assertSame(2, $result[3]);
    }

    public function testTestOutputDoesNotLeak(): void
    {
        $c = self::CALC;
        $o = self::OUTCOMES;

        // scenario() itself fails when the process prints anything.
        $calc = $this->scenario('phpunit.xml', "\$adapter->build(); return \$run('$c', ['$c::testEchoingTest']);");
        $outcomes = $this->scenario('phpunit.outcomes.xml', "\$adapter->build(); \$run('$o'); return 'done';");

        self::assertSame([['start', "$c::testEchoingTest"], ['end', "$c::testEchoingTest", 'pass']], $calc);
        self::assertSame('done', $outcomes);
    }

    /**
     * The extensions of the configuration are bootstrapped as PHPUnit bootstraps them, with their parameters, and see
     * the run's events in PHPUnit's order: up to TestRunner\ExecutionStarted as in PHPUnit's own run of the same
     * configuration, once, on the first build(); then the events of the tests the adapter runs; and the end events,
     * which finish() emits once, as PHPUnit's last ones. GateTest passes only when the extension saw TestRunner\Started.
     * The adapter runs each class suite on its own, so the TestSuite\Started of the suites above the classes (the
     * configuration's and each <testsuite>, which PHPUnit's log has after ExecutionStarted) are not emitted.
     */
    public function testExtensionsSeeTheRunEventsInPhpunitsOrder(): void
    {
        $log = sys_get_temp_dir() . '/strain-extension-' . bin2hex(random_bytes(4)) . '.log';
        putenv("STRAIN_EXTENSION_LOG=$log");
        try {
            [$outcomes, $issues] = $this->scenario('phpunit.extension-gate.xml', self::RUN_ALL_OUTCOMES . <<<'PHP'
                $adapter->finish();
                $adapter->finish();
                return [$outcomes, $adapter->runnerIssues()];
                PHP);
            $ours = self::eventsLogged($log);
            unlink($log);

            self::assertSame(0, self::runPhpunit('phpunit.extension-gate.xml', []), 'PHPUnit itself fails the fixture');
            $phpunits = self::eventsLogged($log);
            unlink($log);
        } finally {
            putenv('STRAIN_EXTENSION_LOG');
        }

        $g = 'Fixture\TestsExtension\GateTest';
        self::assertSame(["$g::testTheRunHasStarted" => 'pass', "$g::testAdd" => 'pass', "$g::testMax" => 'pass'], $outcomes);
        self::assertSame([], $issues);

        // PHPUnit sorts the suite (resolveDependencies is on by default) between the two start events.
        $start = ['bootstrap mark=gate', 'TestRunner\Started', 'TestSuite\Sorted', 'TestRunner\ExecutionStarted'];
        $end = ['TestRunner\ExecutionFinished', 'TestRunner\Finished'];
        self::assertSame($start, array_slice($phpunits, 0, 4), implode("\n", $phpunits));
        self::assertSame($end, array_slice($phpunits, -2), implode("\n", $phpunits));
        self::assertSame(
            [...$start, 'TestSuite\Started', 'Test\PreparationStarted', 'Test\PreparationStarted', 'Test\PreparationStarted', ...$end],
            $ours,
        );
    }

    /**
     * An extension PHPUnit cannot bootstrap (its class does not exist) is the test runner warning PHPUnit reports for
     * it, which fails PHPUnit's run and so the baseline.
     */
    public function testExtensionThatCannotBeBootstrappedFailsAsPhpunitsRunDoes(): void
    {
        self::assertNotSame(0, self::runPhpunit('phpunit.extension-missing.xml', []), 'PHPUnit itself passes the fixture');
        self::assertSame(
            'BaselineFailed: Baseline tests failed: PHPUnit test runner warning: Cannot bootstrap extension because class'
                . ' Fixture\Extension\Missing does not exist',
            $this->scenario('phpunit.extension-missing.xml', self::BUILD_FAILURE),
        );
    }

    /**
     * PHPUnit 10.5's Application builds the test suite before it bootstraps the extensions, 11 and later after; the
     * adapter follows each. The test of phpunit.extension-build.xml extends a class only its extension's bootstrap
     * declares: PHPUnit 10.5 fails to load it and so does the adapter, later majors build and pass it.
     */
    public function testTheSuiteIsBuiltBeforeOrAfterTheExtensionsAsPhpunitBuildsIt(): void
    {
        $phpunit = self::runPhpunit('phpunit.extension-build.xml', []);
        $built = $this->scenario('phpunit.extension-build.xml', <<<'PHP'
            try {
                return array_keys($adapter->build());
            } catch (\Throwable $e) {
                return get_class($e) . ': ' . $e->getMessage();
            }
            PHP);

        if (FixturePhpunit::major() === 10) {
            self::assertNotSame(0, $phpunit);
            self::assertSame('Error: Class "Fixture\TestsExtensionBuild\ProvidedTestCase" not found', $built);
        } else {
            self::assertSame(0, $phpunit);
            self::assertSame(['Fixture\TestsExtensionBuild\NeedsExtensionTest'], $built);
        }
    }

    /** finish() before any build() emits nothing: no run was started. */
    public function testFinishBeforeABuildEmitsNothing(): void
    {
        $log = sys_get_temp_dir() . '/strain-extension-' . bin2hex(random_bytes(4)) . '.log';
        putenv("STRAIN_EXTENSION_LOG=$log");
        try {
            $this->scenario('phpunit.extension-gate.xml', '$adapter->finish(); return null;');
            $ours = self::eventsLogged($log);
            unlink($log);
        } finally {
            putenv('STRAIN_EXTENSION_LOG');
        }

        self::assertSame(['bootstrap mark=gate'], $ours);
    }

    /**
     * The shared process collects no code coverage, so an extension that requires its collection is a reason to run
     * the whole suite elsewhere: build() refuses the suite, naming each extension, unless every test is left to the
     * fallback run (fallbackAll()), as the worker does then.
     */
    public function testExtensionThatRequiresCodeCoverageCollectionIsRefused(): void
    {
        [$reasons, $failure] = $this->scenario('phpunit.extension-coverage.xml', <<<'PHP'
            $reasons = $adapter->wholeSuiteFallbackReasons();
            try {
                $adapter->build();
            } catch (\Strain\Runtime\UnsupportedSuite $e) {
                return [$reasons, 'UnsupportedSuite: ' . $e->getMessage()];
            }
            return [$reasons, 'built'];
            PHP);

        // Each extension that requires it is named, not only the first.
        $expected = [
            'the PHPUnit extension Fixture\Extension\RequiresCoverage, which requires code coverage collection',
            'the PHPUnit extension Fixture\Extension\AlsoRequiresCoverage, which requires code coverage collection',
        ];
        self::assertSame($expected, $reasons);
        self::assertSame(self::unsupported(...$expected), $failure);
        self::assertSame([], $this->scenario('phpunit.extension-gate.xml', 'return $adapter->wholeSuiteFallbackReasons();'));

        [$built, $fallback, $coverage] = $this->scenario('phpunit.extension-coverage.xml', <<<'PHP'
            $adapter->fallbackAll('everything');
            return [$adapter->build(), $adapter->fallbackTests(), $adapter->requiresCodeCoverage()];
            PHP);
        self::assertSame([], $built);
        self::assertSame(['testTheRunHasStarted', 'testAdd', 'testMax'], array_map(static fn (string $id): string => substr($id, strpos($id, '::') + 2), array_keys($fallback)));
        self::assertSame(['everything'], array_values(array_unique($fallback)));
        self::assertTrue($coverage);
        self::assertFalse($this->scenario('phpunit.extension-gate.xml', 'return $adapter->requiresCodeCoverage();'));
    }

    /**
     * An extension that replaces PHPUnit's output (replaceOutput(), replaceProgressOutput(), replaceResultOutput()) and
     * prints its own runs, but nothing it prints gets out: the tool prints no output of PHPUnit to replace.
     */
    public function testExtensionReplacingTheOutputRunsAndPrintsNothing(): void
    {
        $log = sys_get_temp_dir() . '/strain-extension-' . bin2hex(random_bytes(4)) . '.log';
        putenv("STRAIN_EXTENSION_LOG=$log");
        try {
            // scenario() itself fails when the process prints anything.
            [$outcomes, $issues] = $this->scenario('phpunit.extension-output.xml', self::RUN_ALL_OUTCOMES . <<<'PHP'
                $adapter->finish();
                return [$outcomes, $adapter->runnerIssues()];
                PHP);
            $ours = self::eventsLogged($log);
            unlink($log);
        } finally {
            putenv('STRAIN_EXTENSION_LOG');
        }

        self::assertSame(['pass', 'pass', 'pass'], array_values($outcomes));
        self::assertSame([], $issues);
        self::assertSame(['bootstrap mark=output', 'replaces-output', 'TestRunner\Started'], array_slice($ours, 0, 3));
        self::assertSame('TestRunner\Finished', $ours[count($ours) - 1]);
    }

    /**
     * Extensions in the configuration's extensionsDirectory (PHARs with a phar.io manifest) are loaded as PHPUnit loads
     * them, before the configured extensions are bootstrapped; one of them is bootstrapped from its PHAR, in PHPUnit's
     * own run and in the adapter.
     */
    public function testExtensionsFromThePharDirectoryAreLoadedAsPhpunitLoadsThem(): void
    {
        $project = dirname(__DIR__) . '/fixtures/project';
        $dir = sys_get_temp_dir() . '/strain-phar-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $config = 'phpunit.extension-phar-' . basename($dir) . '.xml';
        $log = $dir . '/events.log';
        putenv("STRAIN_EXTENSION_LOG=$log");
        try {
            self::buildPharExtension($dir . '/extension.phar');
            file_put_contents($project . '/' . $config, str_replace(
                ['<phpunit ', '<bootstrap class="Fixture\Extension\StartedGate">'],
                ['<phpunit extensionsDirectory="' . $dir . '" ', '<bootstrap class="Fixture\PharExtension\LoggedFromPhar"/><bootstrap class="Fixture\Extension\StartedGate">'],
                (string) file_get_contents($project . '/phpunit.extension-gate.xml'),
            ));

            [$outcomes, $issues] = $this->scenario($config, self::RUN_ALL_OUTCOMES . 'return [$outcomes, $adapter->runnerIssues()];');
            $ours = self::eventsLogged($log);
            unlink($log);
            self::assertSame(0, self::runPhpunit($config, []), 'PHPUnit itself fails the fixture');
            $phpunits = self::eventsLogged($log);
            unlink($log);
        } finally {
            putenv('STRAIN_EXTENSION_LOG');
            @unlink($project . '/' . $config);
            @unlink($dir . '/extension.phar');
            @rmdir($dir);
        }

        self::assertSame(['pass', 'pass', 'pass'], array_values($outcomes));
        self::assertSame([], $issues);
        self::assertSame(['phar-extension', 'bootstrap mark=gate'], array_slice($phpunits, 0, 2));
        self::assertSame(['phar-extension', 'bootstrap mark=gate'], array_slice($ours, 0, 2));
    }

    /**
     * Writes a PHAR holding the PHPUnit extension Fixture\PharExtension\LoggedFromPhar (its bootstrap appends
     * "phar-extension <pid>" to the STRAIN_EXTENSION_LOG file) and the phar.io manifest PHPUnit's PharLoader reads.
     */
    private static function buildPharExtension(string $file): void
    {
        $manifest = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phar xmlns="https://phar.io/xml/manifest/1.0">
                <contains name="strain/fixture-phar-extension" version="1.0.0" type="extension">
                    <extension for="phpunit/phpunit" compatible="^10.5 || ^11.5 || ^12.0 || ^13.5"/>
                </contains>
                <copyright>
                    <author name="php-strain" email="noreply@example.com"/>
                    <license type="BSD-3-Clause" url="https://opensource.org/licenses/BSD-3-Clause"/>
                </copyright>
                <requires>
                    <php version="^8.3"/>
                </requires>
            </phar>
            XML;
        $extension = <<<'PHP'
            <?php
            namespace Fixture\PharExtension;
            final class LoggedFromPhar implements \PHPUnit\Runner\Extension\Extension
            {
                public function bootstrap(\PHPUnit\TextUI\Configuration\Configuration $configuration, \PHPUnit\Runner\Extension\Facade $facade, \PHPUnit\Runner\Extension\ParameterCollection $parameters): void
                {
                    file_put_contents((string) getenv('STRAIN_EXTENSION_LOG'), 'phar-extension ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
                }
            }
            PHP;
        $build = sprintf(
            '$phar = new Phar(%s, 0, "extension.phar"); $phar->addFromString("manifest.xml", %s); $phar->addFromString("LoggedFromPhar.php", %s);'
            . ' $phar->setStub(%s);',
            var_export($file, true),
            var_export($manifest, true),
            var_export($extension, true),
            var_export('<?php Phar::mapPhar("extension.phar"); require "phar://extension.phar/LoggedFromPhar.php"; __HALT_COMPILER();', true),
        );
        $process = proc_open([PHP_BINARY, '-d', 'phar.readonly=0', '-r', $build], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), "building the PHAR failed:\n$output");
    }

    /**
     * The lines the fixture extensions appended to a log (see Fixture\Extension\StartedGate), without their pids.
     *
     * @return list<string>
     */
    private static function eventsLogged(string $log): array
    {
        self::assertFileExists($log);

        return array_map(
            static fn (string $line): string => (string) preg_replace('/ \d+$/', '', $line),
            file($log, FILE_IGNORE_NEW_LINES) ?: [],
        );
    }

    /**
     * Runs the fixture project's own PHPUnit on $config with its output discarded, recording no result cache or test
     * run history.
     *
     * @param list<string> $arguments
     * @return int its exit code
     */
    private static function runPhpunit(string $config, array $arguments): int
    {
        $project = dirname(__DIR__) . '/fixtures/project';
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'memory_limit=128M', $project . '/vendor/bin/phpunit', '-c', $config,
                FixturePhpunit::major() >= 13 ? '--do-not-record-test-run-history' : '--do-not-cache-result', ...$arguments,
            ],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $project,
        );
        self::assertIsResource($process);

        return proc_close($process);
    }

    /** What build() reports for a suite it refuses for $features (see BUILD_FAILURE). */
    private static function unsupported(string ...$features): string
    {
        return 'UnsupportedSuite: ' . (new \Strain\Runtime\UnsupportedSuite(array_values($features)))->getMessage();
    }

    /**
     * Runs the fixture project's own PHPUnit on $config and returns the tests in the order it prepared them. It records
     * no result cache or test run history (which would change the order of its next run).
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function phpunitOrder(string $config, array $arguments): array
    {
        $project = dirname(__DIR__) . '/fixtures/project';
        $log = sys_get_temp_dir() . '/strain-order-' . bin2hex(random_bytes(4)) . '.txt';
        $process = proc_open(
            [
                PHP_BINARY, $project . '/vendor/bin/phpunit', '-c', $config, '--log-events-text', $log,
                FixturePhpunit::major() >= 13 ? '--do-not-record-test-run-history' : '--do-not-cache-result', ...$arguments,
            ],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $project,
        );
        self::assertIsResource($process);
        proc_close($process);
        $text = (string) file_get_contents($log);
        unlink($log);
        preg_match_all('/Test Preparation Started \((.+)\)$/m', $text, $m);
        self::assertNotSame([], $m[1], "PHPUnit ran no test for $config");

        return $m[1];
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string}> $events
     * @return array<string, string> test method => outcome of its end event
     */
    private static function endOutcomes(mixed $events, string $class): array
    {
        self::assertIsArray($events, is_string($events) ? $events : '');
        $outcomes = [];
        foreach ($events as $event) {
            if ($event[0] === 'end') {
                $outcomes[substr($event[1], strlen($class) + 2)] = $event[2];
            }
        }

        return $outcomes;
    }

    /**
     * Boots the adapter over a fixture config in a fresh PHP process, runs $body and returns its result,
     * or the message of the UnsupportedSuite that boot() threw. Fails when the process prints anything
     * or exits abnormally. What PHP itself logs (an issue nothing handled) goes to a file of its own, whatever
     * the configuration this suite runs on, and is left in $phpLog.
     *
     * @param string|null $autoload code loaded instead of the fixture project's autoloader
     * @param int|null $randomSeed passed to boot()
     */
    private function scenario(string $config, string $body, ?string $autoload = null, ?int $randomSeed = null): mixed
    {
        $root = dirname(__DIR__, 2);
        $project = $root . '/tests/fixtures/project';
        $dir = sys_get_temp_dir() . '/strain-adapter-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $script = $dir . '/scenario.php';
        $resultFile = $dir . '/result.json';
        $logFile = $dir . '/php.log';
        $autoloadFile = $project . '/vendor/autoload.php';
        if ($autoload !== null) {
            $autoloadFile = $dir . '/autoload.php';
            file_put_contents($autoloadFile, $autoload);
        }

        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                declare(strict_types=1);
                require %s;
                require %s;
                try {
                    $adapter = \Strain\Runtime\PhpUnitAdapter::boot(%s, %s);
                } catch (\Strain\Runtime\UnsupportedSuite $e) {
                    file_put_contents(%s, json_encode($e->getMessage(), JSON_THROW_ON_ERROR));
                    return;
                }
                %s
                $result = (static function () use ($adapter, $run, &$ok) {
                %s
                })();
                file_put_contents(%s, json_encode($result, JSON_THROW_ON_ERROR));
                PHP,
            var_export($autoloadFile, true),
            var_export($root . '/src/Runtime/autoload.php', true),
            var_export($project . '/' . $config, true),
            var_export($randomSeed, true),
            var_export($resultFile, true),
            self::RUN,
            $body,
            var_export($resultFile, true),
        ));

        // With no error_log PHP logs to stderr under log_errors=On (php.ini-production), and displays on stdout under
        // display_errors=On (no php.ini), where the adapter must keep anything printed while the suite is built from.
        // memory_limit is pinned because PHPUnit 13's check of the PHP configuration warns about a limited one, and
        // which PHP runs the tests decides the default (128M with no php.ini in the image, -1 on GitHub's runners).
        $process = proc_open(
            [PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $logFile, '-d', 'memory_limit=128M', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $project,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        // Each entry without the date PHP puts first.
        $this->phpLog = preg_replace('/^\[[^]]*] /', '', is_file($logFile) ? file($logFile, FILE_IGNORE_NEW_LINES) : []);
        @unlink($logFile);
        $result = is_file($resultFile) ? file_get_contents($resultFile) : null;
        @unlink($resultFile);
        if ($autoload !== null) {
            unlink($autoloadFile);
        }
        unlink($script);
        rmdir($dir);

        self::assertSame(0, $exitCode, "scenario failed:\n$stdout\n$stderr");
        self::assertSame('', $stdout, 'nothing may reach stdout');
        self::assertSame('', $stderr, 'nothing may reach stderr');
        self::assertIsString($result);

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }
}
