<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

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
     * Each major reports exactly this for these fixtures (see the comments in their configurations).
     */
    public function testDeprecationsWhileTheSuiteIsBuiltCountAsPhpunitCountsThem(): void
    {
        $collected = FixturePhpunit::major() >= 12;

        $load = 'Fixture\TestsBuildDeprecationLoad\LoadDeprecationTest';
        $events = $this->scenario('phpunit.build-deprecation-load.xml', "\$adapter->build(); return \$run('$load');");
        self::assertSame(
            ['testFirst' => $collected ? 'warned' : 'pass', 'testSecond' => $collected ? 'warned' : 'pass'],
            self::endOutcomes($events, $load),
        );

        // Also when the test runs alone, as in a child that runs one mutant's tests.
        $events = $this->scenario('phpunit.build-deprecation-load.xml', "\$adapter->build(); return \$run('$load', ['$load::testSecond']);");
        self::assertSame(['testSecond' => $collected ? 'warned' : 'pass'], self::endOutcomes($events, $load));

        $provider = 'Fixture\TestsBuildDeprecationProvider\ProviderDeprecationTest';
        $events = $this->scenario('phpunit.build-deprecation-provider.xml', "\$adapter->build(); return \$run('$provider');");
        self::assertSame(
            ['testWithProvider with data set "one"' => $collected ? 'warned' : 'pass', 'testWithoutProvider' => 'pass'],
            self::endOutcomes($events, $provider),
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
     * A suite php-strain refuses (exit 3) is refused even when PHPUnit would also warn about its configuration
     * (exit 2): the refusal is what the user has to fix first.
     */
    public function testUnsupportedFeatureWinsOverPhpunitWarningsAboutTheConfiguration(): void
    {
        foreach (['phpunit.unsupported-trigger.xml', 'phpunit.unsupported-baseline.xml'] as $config) {
            $message = $this->scenario($config, self::BUILD_FAILURE);

            self::assertStringStartsWith('UnsupportedSuite: ', $message, $config);
            self::assertStringContainsString('the PHPT test', $message, $config);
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
     * and PHPUnit 12 has no expects() on stubs, so the fixture means something on 11 only.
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

    /** The version is checked before any other PHPUnit class is touched, so a project on another major gets a clear refusal. */
    public function testUnsupportedPhpunitMajorIsRefusedAtBoot(): void
    {
        foreach (['9.6.0' => self::PHPUNIT_9_AUTOLOAD, '14.0.1' => self::PHPUNIT_14_AUTOLOAD, '5.7.27' => self::PHPUNIT_5_AUTOLOAD] as $version => $autoload) {
            $message = $this->scenario('phpunit.xml', 'return "booted";', $autoload);

            self::assertSame("PHPUnit $version is not supported; php-strain supports PHPUnit 10.5, 11.5, 12.", $message, $version);
        }
    }

    /** Of PHPUnit 10 and 11 only the last minor is supported; an earlier one is refused, naming the minimum. */
    public function testPhpunitMinorBelowTheMinimumIsRefusedAtBoot(): void
    {
        foreach (['10.4.2', '10.0.0', '11.4.4'] as $version) {
            $message = $this->scenario('phpunit.xml', 'return "booted";', sprintf(self::PHPUNIT_MINOR_AUTOLOAD, $version));

            self::assertSame("PHPUnit $version is not supported; php-strain supports PHPUnit 10.5, 11.5, 12.", $message, $version);
        }
    }

    public function testMissingPhpunitIsRefusedAtBoot(): void
    {
        $message = $this->scenario('phpunit.xml', 'return "booted";', '<?php');

        self::assertSame('PHPUnit is not installed in the project; php-strain needs PHPUnit 10.5, 11.5, 12.', $message);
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
     * @param list<array{0: string, 1: string, 2?: string}> $events
     * @return array<string, string> test method => outcome of its end event
     */
    private static function endOutcomes(array $events, string $class): array
    {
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
     * or exits abnormally.
     *
     * @param string|null $autoload code loaded instead of the fixture project's autoloader
     */
    private function scenario(string $config, string $body, ?string $autoload = null): mixed
    {
        $root = dirname(__DIR__, 2);
        $project = $root . '/tests/fixtures/project';
        $dir = sys_get_temp_dir() . '/strain-adapter-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $script = $dir . '/scenario.php';
        $resultFile = $dir . '/result.json';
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
                    $adapter = \Strain\Runtime\PhpUnitAdapter::boot(%s);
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
            var_export($resultFile, true),
            self::RUN,
            $body,
            var_export($resultFile, true),
        ));

        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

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
