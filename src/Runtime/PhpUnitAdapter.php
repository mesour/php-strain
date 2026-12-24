<?php

declare(strict_types=1);

namespace Strain\Runtime;

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Event\Code\Test as TestValue;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\AfterLastTestMethodErrored;
use PHPUnit\Event\Test\AfterLastTestMethodErroredSubscriber;
use PHPUnit\Event\Test\ConsideredRisky;
use PHPUnit\Event\Test\ConsideredRiskySubscriber;
use PHPUnit\Event\Test\DeprecationTriggered;
use PHPUnit\Event\Test\DeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\BeforeFirstTestMethodErrored;
use PHPUnit\Event\Test\BeforeFirstTestMethodErroredSubscriber;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\NoticeTriggered;
use PHPUnit\Event\Test\NoticeTriggeredSubscriber;
use PHPUnit\Event\Test\PhpDeprecationTriggered;
use PHPUnit\Event\Test\PhpDeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\PhpNoticeTriggered;
use PHPUnit\Event\Test\PhpNoticeTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitDeprecationTriggered;
use PHPUnit\Event\Test\PhpunitDeprecationTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitErrorTriggered;
use PHPUnit\Event\Test\PhpunitErrorTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitNoticeTriggered;
use PHPUnit\Event\Test\PhpunitNoticeTriggeredSubscriber;
use PHPUnit\Event\Test\PhpunitWarningTriggered;
use PHPUnit\Event\Test\PhpunitWarningTriggeredSubscriber;
use PHPUnit\Event\Test\PhpWarningTriggered;
use PHPUnit\Event\Test\PhpWarningTriggeredSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\Test\WarningTriggered;
use PHPUnit\Event\Test\WarningTriggeredSubscriber;
use PHPUnit\Event\TestSuite\Skipped as SuiteSkipped;
use PHPUnit\Event\TestSuite\SkippedSubscriber as SuiteSkippedSubscriber;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Runner\Baseline\CannotLoadBaselineException;
use PHPUnit\Runner\Baseline\Reader as BaselineReader;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\Runner\PhpConfiguration\PhpConfigurationChecker;
use PHPUnit\Runner\TestSuiteSorter;
use PHPUnit\Runner\Version;
use PHPUnit\TestRunner\IssueFilter;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use PHPUnit\TextUI\Configuration\Builder;
use PHPUnit\TextUI\Configuration\Configuration;
use PHPUnit\TextUI\Configuration\SourceFilter;

/**
 * Builds the project's PHPUnit suite (PHPUnit 10.5, 11.5, 12, 13.5, see SUPPORTED_MAJORS and MINIMUM_MINORS) inside the
 * current process and runs chosen tests of one class (with its class-level fixtures), reporting each test through
 * callbacks.
 *
 * This, the SuiteFactory implementations and FallbackTests are the only files that touch PHPUnit's internal API. It
 * prints nothing: output of tests, hooks, data providers, the bootstrap and the extensions is discarded. It holds no
 * open resources, so a process forked after build() can call runClass() on its own copy.
 *
 * The configuration's PHPUnit extensions are bootstrapped as PHPUnit bootstraps them and see the run's events: the
 * start events TextUI\TestRunner::run() emits before the first test come with the first build() of the process, the
 * end events with finish(). What they ask of PHPUnit's output (replaceOutput() and the like) changes nothing, as the
 * adapter prints no output of PHPUnit's; code coverage collection it cannot provide, see wholeSuiteFallbackReasons().
 *
 * Tests it cannot run as PHPUnit runs them it leaves out of build(): fallback tests (see fallbackTests()), which run
 * through the project's own PHPUnit instead, and excluded tests (see excludedTests()), which take no part.
 */
final class PhpUnitAdapter
{
    /** @var list<int> PHPUnit major versions boot() accepts */
    public const SUPPORTED_MAJORS = [10, 11, 12, 13];

    /**
     * major => its lowest supported minor, for the majors not supported from .0: 13.0 to 13.4 lack what
     * SuiteFactory13 and the adapter use of 13.5 (RandomNumberGeneratorSeeder, Configuration::failOnSelfDeprecation()
     * and the other deprecation trigger settings). Every 12.x is supported: the adapter checks what appeared within 12
     * (the failOnPhpunitNotice/Warning settings, collected issues while the suite is built) before using it.
     *
     * @var array<int, int>
     */
    private const MINIMUM_MINORS = [10 => 5, 11 => 5, 13 => 5];

    private static bool $booted = false;

    /** @var array<class-string, TestSuite> class suites from the last build() not run yet */
    private array $classSuites = [];

    /** @var array<string, list<string>> */
    private array $dependencies = [];

    /** @var array<string, string> see fallbackTests() */
    private array $fallbackTests = [];

    /** @var array<string, string> see excludedTests() */
    private array $excludedTests = [];

    /** The reason of every test the shared process would run, when all of them go to the fallback run (fallbackAll()). */
    private ?string $fallbackAll = null;

    /** @var list<string> regular expressions of fallbackMatching(), each matched against a test's Class::method */
    private array $fallbackPatterns = [];

    /** @var ?array{class: string, ids: array<string, string>, onStart: Closure, onEnd: Closure} state of the running runClass() */
    private ?array $run = null;

    private ?string $current = null;
    private float $currentStartedAt = 0.0;
    private bool $currentFailed = false;
    private bool $currentSkipped = false;
    private bool $currentWarned = false;

    /** @var array<string, true> tests reported by the running runClass() */
    private array $reported = [];

    /** Outcome for tests a class-level failure or skip kept from running. */
    private ?Outcome $classOutcome = null;

    /** Whether a stopOn* setting was already met when the last build() ran, by tests run before it. */
    private bool $stoppedAtBuild = false;

    /** Whether a class-level hook (before- or after-class) of the running runClass() errored. */
    private bool $classHookErrored = false;

    /** Whether the first build() configured the deprecation triggers. */
    private bool $triggersConfigured = false;

    /** @var list<string> PHPUnit test runner warnings about the configuration not reported yet, see runnerIssues() */
    private array $runnerWarnings = [];

    /**
     * @var list<string> what fails PHPUnit's run whatever its settings and was not reported yet (PHPUnit errors
     *                   raised while the suite was built, PHPUnit 13's unusable cache directory), see runnerIssues()
     */
    private array $buildErrors = [];

    /** @var array<string, int> by getter: how many events of that list of PHPUnit's result runnerIssues() has seen */
    private array $seenEvents = [];

    /** @var list<string> see wholeSuiteFallbackReasons() */
    private array $wholeSuiteFallbackReasons = [];

    /** see requiresCodeCoverage() */
    private bool $requiresCodeCoverage = false;

    /** Whether a build() emitted the run's start events (TestRunner\Started ... TestRunner\ExecutionStarted). */
    private bool $runStarted = false;

    /** Whether finish() emitted the run's end events. */
    private bool $runFinished = false;

    /** The suite boot() loaded on PHPUnit 10.5 before the extensions, or what loading it threw; the first build()'s. */
    private TestSuite|\Throwable|null $loaded = null;

    /**
     * @param array<string, bool> $failsOn issue kind => whether it makes PHPUnit's run fail, see failingIssues()
     */
    private function __construct(
        private readonly Configuration $configuration,
        private readonly array $failsOn,
        private readonly ?IssueFilter $issueFilter,
        private readonly SuiteFactory $suiteFactory,
        private readonly int $major,
    ) {
    }

    /**
     * Loads the configuration and bootstrap and seals PHPUnit's event system; once per process.
     *
     * @param int|null $randomSeed the seed of a random order, as randomSeed() of an earlier process returned it, so
     *                             that this process orders the tests as that one (PHPUnit takes the clock's second);
     *                             null = the configuration's. It is meant for the configuration it came from: on
     *                             PHPUnit 13 it also turns on seeding the random number generators, as --random-seed does
     * @throws UnsupportedSuite when the project has no PHPUnit or one of a version not supported (another major,
     *                          or a minor below MINIMUM_MINORS)
     */
    public static function boot(string $phpunitXmlPath, ?int $randomSeed = null): self
    {
        // Before any other PHPUnit class is touched: on another major they may not exist or behave differently.
        // Only id() exists on every version (majorVersionNumber() is new in 10); PHPUnit 5 and older
        // have the class without a namespace.
        $version = match (true) {
            class_exists(Version::class) => Version::id(),
            class_exists('PHPUnit_Runner_Version') => \PHPUnit_Runner_Version::id(),
            default => throw UnsupportedSuite::phpunitVersion(null, self::supportedVersions()),
        };
        $parts = explode('.', $version);
        $major = (int) $parts[0];
        if (!in_array($major, self::SUPPORTED_MAJORS, true) || (int) ($parts[1] ?? 0) < (self::MINIMUM_MINORS[$major] ?? 0)) {
            throw UnsupportedSuite::phpunitVersion($version, self::supportedVersions());
        }

        if (self::$booted) {
            throw new LogicException('PhpUnitAdapter can be booted only once per process.');
        }
        self::$booted = true;

        // PHPUnit 13 deprecates --do-not-cache-result (a test runner deprecation); the adapter records no test run
        // history (no result cache) on any major, as it never registers PHPUnit's handler for it.
        // PHPUnit 13 reads the seed from the configuration wherever it seeds (the order, every test and data provider),
        // so it comes as --random-seed, which changes nothing else of the merged configuration and warns of nothing;
        // 12 warns about --random-order-seed without --order-by=random, so 10.5 to 12 get it in SuiteFactory10.
        $argv = ['phpunit', '--configuration', $phpunitXmlPath];
        if ($major >= 13 && $randomSeed !== null) {
            $argv[] = '--random-seed=' . $randomSeed;
        }
        $configuration = (new Builder())->build($major >= 13 ? $argv : [...$argv, '--do-not-cache-result']);
        self::loadSuiteFactory($major >= 13 ? 'SuiteFactory13' : 'SuiteFactory10');
        $adapter = new self(
            $configuration,
            self::failingIssues($configuration, $major),
            // PHPUnit 10.5 has no issue filter, see countsOnPhpunit10().
            class_exists(IssueFilter::class) ? new IssueFilter($configuration->source()) : null,
            $major >= 13 ? new SuiteFactory13() : new SuiteFactory10($randomSeed),
            $major,
        );

        // PHPUnit 13's Application does not start a run whose cache directory it cannot use (exit 2), whatever it would
        // write there (the do-not-cache-result option changes nothing); it creates the directory as PHPUnit does.
        if ($major >= 13 && $configuration->hasCacheDirectory()) {
            $directory = $configuration->cacheDirectory();
            if (!\PHPUnit\Util\Filesystem::createDirectory($directory)) {
                $adapter->buildErrors[] = sprintf('Cache directory "%s" cannot be created', $directory);
            } elseif (!\PHPUnit\Util\Filesystem::isWritableDirectory($directory)) {
                $adapter->buildErrors[] = sprintf('Cache directory "%s" cannot be written to', $directory);
            }
        }

        self::silently(static function () use ($configuration, $adapter): void {
            $adapter->suiteFactory->applyPhpSettings($configuration);

            self::loadBootstraps($configuration);

            // As PHPUnit's Application does: after the bootstrap scripts, before anything else of the run is set up and
            // the event facade is sealed (the extensions register their subscribers). PHPUnit 10.5's Application builds
            // the test suite in between (11 and later once the facade is sealed, as build() does), so on 10.5 a suite
            // with extensions is loaded here, and the first build() takes it.
            if (!$configuration->noExtensions()) {
                if ($adapter->major === 10 && ($configuration->extensionBootstrappers() !== [] || $configuration->hasPharExtensionDirectory())) {
                    try {
                        $adapter->loaded = $adapter->suiteFactory->load($configuration);
                    } catch (\Throwable $e) {
                        // Thrown by build(), where a refusal of the suite wins over it.
                        $adapter->loaded = $e;
                    }
                }
                foreach ($adapter->suiteFactory->bootstrapExtensions($configuration) as $extension) {
                    $adapter->requiresCodeCoverage = true;
                    $adapter->wholeSuiteFallbackReasons[] = "the PHPUnit extension $extension, which requires code coverage collection";
                }
            }
        });

        if ($major >= 13) {
            $adapter->warnAsPhpunit13Does('history');
        }

        // As PHPUnit's Application does: issues in the baseline are then marked ignoredByBaseline().
        if ($configuration->source()->useBaseline()) {
            try {
                $baseline = (new BaselineReader())->read($configuration->source()->baseline());
                // PHPUnit 10 names the method use().
                $errorHandler = ErrorHandler::instance();
                method_exists($errorHandler, 'useBaseline') ? $errorHandler->useBaseline($baseline) : $errorHandler->use($baseline);
            } catch (CannotLoadBaselineException $e) {
                // Reported by build(), so that a refusal of the suite wins over it.
                $adapter->runnerWarnings[] = $e->getMessage() !== '' || $major < 13 ? $e->getMessage() : 'Cannot load baseline';
            }
        }
        if ($major >= 13) {
            $adapter->warnAsPhpunit13Does('php');
        }

        // Both register their own subscribers, which is impossible once the facade is sealed.
        TestResultFacade::init();
        // New in PHPUnit 11.
        if (class_exists(DeprecationCollector::class)) {
            DeprecationCollector::init();
        }
        $adapter->subscribe();
        EventFacade::instance()->seal();

        // PHPUnit 13's Application configures these once the facade is sealed and before the suite is built (12 and
        // older: deprecation triggers after building it, see build()).
        // Silently: looking the classes and functions up autoloads project code, and the constructors are the project's.
        if ($major >= 13) {
            $adapter->triggersConfigured = true;
            self::silently(static function () use ($adapter): void {
                $adapter->configureDeprecationTriggers();
                $adapter->configureIssueTriggerResolversAndDeprecationFilters();
                $adapter->warnAsPhpunit13Does('index');
            });
        }

        return $adapter;
    }

    /**
     * Loads the suite factory by path from this copy of the tool: the project's autoloader, registered after the
     * runtime's and prepended, can know these classes from another installed copy. Each names PHPUnit classes that
     * exist only on the majors it is for, so only the one picked is loaded.
     */
    private static function loadSuiteFactory(string $factory): void
    {
        if (!interface_exists(SuiteFactory::class, false)) {
            require_once __DIR__ . '/SuiteFactory.php';
        }
        if (!class_exists(__NAMESPACE__ . '\\' . $factory, false)) {
            require_once __DIR__ . '/' . $factory . '.php';
        }
    }

    /** @return list<string> the supported versions as the refusal names them: "10.5" (10.5 and later 10.x), "12" (any 12.x) */
    private static function supportedVersions(): array
    {
        return array_map(
            static fn (int $major): string => isset(self::MINIMUM_MINORS[$major]) ? $major . '.' . self::MINIMUM_MINORS[$major] : (string) $major,
            self::SUPPORTED_MAJORS,
        );
    }

    /**
     * Loads the bootstrap scripts as PHPUnit's Application does: the main one, then (PHPUnit 12 and newer, as its
     * BootstrapLoader) the <testsuite bootstrap="…"> of each selected test suite, in configuration order. Without a
     * main bootstrap PHPUnit loads none of them.
     */
    private static function loadBootstraps(Configuration $configuration): void
    {
        if (!$configuration->hasBootstrap()) {
            return;
        }

        $load = static function (string $file): void {
            require_once $file;
        };
        $load($configuration->bootstrap());

        if (!method_exists($configuration, 'bootstrapForTestSuite')) {
            return;
        }
        $included = $configuration->includeTestSuites();
        $excluded = $configuration->excludeTestSuites();
        foreach ($configuration->bootstrapForTestSuite() as $testSuite => $file) {
            if (($included !== [] && !in_array($testSuite, $included, true)) || in_array($testSuite, $excluded, true)) {
                continue;
            }
            $load($file);
        }
    }

    /**
     * PHPUnit's test runner warnings and deprecations that are new since the last build() or runnerIssues(), one line
     * each, as far as they fail PHPUnit's run (failOnPhpunitWarning, failOnPhpunitDeprecation). PHPUnit emits them
     * about the configuration and the suite (a configuration that fails schema validation, a test class without
     * tests), and some while tests run (11.5: expects() on a test stub with no test on the call stack). Such an issue
     * fails PHPUnit's whole run, which no single test outcome shows: the recording run fails on it, and a child fails
     * its mutant.
     *
     * On PHPUnit 13 also the issues raised outside of tests (while a test file is loaded), which its result collector
     * keeps as issues of the run once its issue filter and the baseline let them through: they fail the run as a
     * test's issue of their kind would (failOnWarning, failOnNotice, failOnDeprecation and its per-trigger settings),
     * an error always.
     *
     * First the PHPUnit errors raised while the suite was built (see onPhpunitError()), which always fail the run.
     *
     * The runner warnings this adapter finds itself (an unreadable baseline, an undeclared deprecation trigger) come
     * from code of PHPUnit's Application it mirrors without emitting events, so they never appear twice.
     *
     * @return list<string>
     */
    public function runnerIssues(): array
    {
        $result = TestResultFacade::result();
        $newWarnings = [...$this->runnerWarnings, ...self::messagesOf($this->newEvents($result, 'testRunnerTriggeredWarningEvents'))];
        $newDeprecations = self::messagesOf($this->newEvents($result, 'testRunnerTriggeredDeprecationEvents'));
        $this->runnerWarnings = [];

        // A PHPUnit error always fails PHPUnit's run.
        $issues = $this->buildErrors;
        $this->buildErrors = [];
        foreach ($this->failsOn['phpunitWarning'] ? array_unique($newWarnings) : [] as $warning) {
            $issues[] = "PHPUnit test runner warning: $warning";
        }
        foreach ($this->failsOn['phpunitDeprecation'] ? array_unique($newDeprecations) : [] as $deprecation) {
            $issues[] = "PHPUnit test runner deprecation: $deprecation";
        }

        // New in PHPUnit 13 (the getters do not exist before).
        foreach ([
            'testRunnerTriggeredIssueErrorEvents' => ['Error', null],
            'testRunnerTriggeredIssueWarningEvents' => ['Warning', 'warning'],
            'testRunnerTriggeredIssuePhpWarningEvents' => ['PHP warning', 'warning'],
            'testRunnerTriggeredIssueNoticeEvents' => ['Notice', 'notice'],
            'testRunnerTriggeredIssuePhpNoticeEvents' => ['PHP notice', 'notice'],
            'testRunnerTriggeredIssueDeprecationEvents' => ['Deprecation', 'deprecation'],
            'testRunnerTriggeredIssuePhpDeprecationEvents' => ['PHP deprecation', 'deprecation'],
        ] as $getter => [$label, $kind]) {
            foreach ($this->newEvents($result, $getter) as $event) {
                $failsOn = $kind === 'deprecation' ? $this->deprecationKind($event) : $kind;
                if ($failsOn === null || $this->failsOn[$failsOn]) {
                    $issues[] = sprintf('%s triggered outside of tests: %s (%s:%d)', $label, trim($event->message()), $event->file(), $event->line());
                }
            }
        }

        return array_values(array_unique($issues));
    }

    /**
     * The events of one of the result's lists that runnerIssues() has not looked at yet; none when the list is not
     * there on this major.
     *
     * @return list<object>
     */
    private function newEvents(object $result, string $getter): array
    {
        if (!method_exists($result, $getter)) {
            return [];
        }
        $events = $result->$getter();
        $new = array_slice($events, $this->seenEvents[$getter] ?? 0);
        $this->seenEvents[$getter] = count($events);

        return $new;
    }

    /**
     * @param list<object> $events test runner warnings or deprecations
     * @return list<string> their messages without the blank lines they can hold (the validation errors of a configuration)
     */
    private static function messagesOf(array $events): array
    {
        return array_map(static fn (object $event): string => (string) preg_replace('/\n\s*\n/', "\n", trim($event->message())), $events);
    }

    /**
     * Hands the configured deprecation triggers that exist to PHPUnit's error handler, as PHPUnit's
     * Application does once the test suite is built (test files may declare them).
     *
     * Those that do not exist become runner warnings, as in PHPUnit.
     */
    private function configureDeprecationTriggers(): void
    {
        $triggers = ['functions' => [], 'methods' => []];
        $warnings = &$this->runnerWarnings;
        $configured = $this->configuration->source()->deprecationTriggers();
        // New in PHPUnit 13: <deprecationTrigger ignoreUndefinedTriggers="true"> silences the "not declared" warnings.
        $warnUndefined = !($configured['ignoreUndefinedTriggers'] ?? false);

        foreach ($configured['functions'] as $function) {
            if (function_exists($function)) {
                $triggers['functions'][] = $function;
            } elseif ($warnUndefined) {
                $warnings[] = "Function $function cannot be configured as a deprecation trigger because it is not declared";
            }
        }
        foreach ($configured['methods'] as $method) {
            if (!str_contains($method, '::')) {
                $warnings[] = "$method cannot be configured as a deprecation trigger because it is not in ClassName::methodName format";
                continue;
            }
            // PHPUnit 13 splits at the first "::" only and refuses an empty method name.
            [$className, $methodName] = $this->major >= 13 ? explode('::', $method, 2) : explode('::', $method);
            if ($methodName !== '' && class_exists($className) && method_exists($className, $methodName)) {
                $triggers['methods'][] = ['className' => $className, 'methodName' => $methodName];
            } elseif ($warnUndefined) {
                $warnings[] = "Method $className::$methodName cannot be configured as a deprecation trigger because it is not declared";
            }
        }

        if ($triggers !== ['functions' => [], 'methods' => []]) {
            ErrorHandler::instance()->useDeprecationTriggers($triggers);
        }
    }

    /**
     * Hands the configured issue trigger resolvers and deprecation filters (PHPUnit 13) to PHPUnit's error handler, as
     * PHPUnit 13's Application does; a class that does not exist or does not implement the interface is a runner
     * warning, as in PHPUnit.
     */
    private function configureIssueTriggerResolversAndDeprecationFilters(): void
    {
        $source = $this->configuration->source();
        $errorHandler = ErrorHandler::instance();
        $interfaces = [
            'an issue trigger resolver' => [array_reverse($source->issueTriggerResolvers()), 'PHPUnit\\Runner\\IssueTriggerResolver\\Resolver', $errorHandler->addIssueTriggerResolver(...)],
            'a deprecation filter' => [$source->deprecationFilters(), 'PHPUnit\\Runner\\DeprecationFilter', $errorHandler->addDeprecationFilter(...)],
        ];
        foreach ($interfaces as $what => [$classNames, $interface, $add]) {
            foreach ($classNames as $className) {
                if (!class_exists($className)) {
                    $this->runnerWarnings[] = "Class $className cannot be used as $what because it does not exist";
                    continue;
                }
                $instance = new $className();
                if (!$instance instanceof $interface) {
                    $this->runnerWarnings[] = "Class $className cannot be used as $what because it does not implement $interface";
                    continue;
                }
                $add($instance);
            }
        }
    }

    /**
     * The runner warnings PHPUnit 13's Application emits about the configuration before it runs the tests, for the
     * settings that change nothing in the adapter but would fail PHPUnit's run (failOnPhpunitWarning), in the order it
     * emits them: $step 'history' (initializeTestRunHistory(), before the baseline), 'php' (checkPhpConfiguration(),
     * after it), 'index' (initializeTestIndex(), after the triggers, filters and resolvers, while building the suite).
     *
     * @param 'history'|'php'|'index' $step
     */
    private function warnAsPhpunit13Does(string $step): void
    {
        $configuration = $this->configuration;
        $warnings = [];
        if ($step === 'history' && !$configuration->recordTestRunHistory()) {
            // The adapter records no history either way, see SuiteFactory13.
            if ($configuration->executionOrderDefects() === TestSuiteSorter::ORDER_DEFECTS_FIRST) {
                $warnings[] = 'Tests cannot be ordered by defects because recording of the test run history is disabled';
            }
            if (in_array($configuration->executionOrder(), [TestSuiteSorter::ORDER_DURATION_ASCENDING, TestSuiteSorter::ORDER_DURATION_DESCENDING], true)) {
                $warnings[] = 'Tests cannot be ordered by duration because recording of the test run history is disabled';
            }
        }
        if ($step === 'php' && $configuration->warnWhenPhpIsNotConfiguredForDevelopment()) {
            foreach ((new PhpConfigurationChecker())->check() as $result) {
                if (!$result->isOk()) {
                    $warnings[] = sprintf(
                        'PHP is not configured for development: %s should be %s, but is %s',
                        $result->name(),
                        $result->valueForConfiguration(),
                        $result->actualValue(),
                    );
                }
            }
        }
        // With a cache directory the index only spares loading files with no selected test.
        if ($step === 'index' && $configuration->cacheTestIndex() && !$configuration->hasCacheDirectory()) {
            $warnings[] = 'Cannot cache the test index because no cache directory is configured';
        }
        array_push($this->runnerWarnings, ...$warnings);
    }

    /**
     * The failOn* attributes Infection adds to the configuration file, set to true, when they are not there: of Risky
     * and Warning, those the file does not have (both with no file, or one that cannot be read). The shared process
     * (failingIssues()) and the fallback runs (FallbackCommand) both go by this.
     *
     * @return list<'Risky'|'Warning'>
     */
    public static function failOnSetByInfection(?string $configurationFile): array
    {
        $root = null;
        if ($configurationFile !== null) {
            $document = new \DOMDocument();
            $root = @$document->load($configurationFile) ? $document->documentElement : null;
        }

        return array_values(array_filter(['Risky', 'Warning'], static fn (string $name): bool => $root === null || !$root->hasAttribute('failOn' . $name)));
    }

    /**
     * Which issues of a passing test make the run fail, as PHPUnit's exit code decides it when
     * Infection runs it: Infection adds failOnRisky="true" and failOnWarning="true" to phpunit.xml
     * when they are not there, everything else follows the configuration.
     *
     * @return array<string, bool>
     */
    private static function failingIssues(Configuration $configuration, int $major): array
    {
        $all = method_exists($configuration, 'failOnAllIssues') && $configuration->failOnAllIssues();
        $failsOn = static function (string $name, bool $whenMissing = false) use ($configuration, $all): bool {
            $method = 'failOn' . $name;
            $on = method_exists($configuration, $method) ? $configuration->$method() : $whenMissing;
            $off = 'doNotFailOn' . $name;

            return ($all || $on) && !(method_exists($configuration, $off) && $configuration->$off());
        };

        $added = self::failOnSetByInfection($configuration->hasConfigurationFile() ? $configuration->configurationFile() : null);
        $setByInfection = static fn (string $name): bool => in_array($name, $added, true);

        // PHPUnit 13 decides per trigger of a deprecation (its FailurePolicy): failOnDeprecation sets all of them,
        // failOn{Self,Direct,Indirect}Deprecation and their doNotFailOn* change one; one whose trigger is unknown
        // follows failOnDeprecation. Before 13 failOnDeprecation decides for all.
        $deprecation = $failsOn('Deprecation');
        $byTrigger = static function (string $trigger) use ($configuration, $deprecation, $major): bool {
            if ($major < 13) {
                return $deprecation;
            }
            $on = $deprecation || $configuration->{'failOn' . $trigger . 'Deprecation'}();

            return $on && !$configuration->{'doNotFailOn' . $trigger . 'Deprecation'}();
        };

        return [
            'risky' => $setByInfection('Risky') || $failsOn('Risky'),
            'warning' => $setByInfection('Warning') || $failsOn('Warning'),
            'deprecation' => $deprecation,
            'selfDeprecation' => $byTrigger('Self'),
            'directDeprecation' => $byTrigger('Direct'),
            'indirectDeprecation' => $byTrigger('Indirect'),
            'notice' => $failsOn('Notice'),
            'emptyTestSuite' => $failsOn('EmptyTestSuite'),
            'incomplete' => $failsOn('Incomplete'),
            'skipped' => $failsOn('Skipped'),
            'phpunitDeprecation' => $failsOn('PhpunitDeprecation'),
            // New in PHPUnit 12, as are PHPUnit notices themselves.
            'phpunitNotice' => $failsOn('PhpunitNotice'),
            // PHPUnit 11 versions without the setting fail on PHPUnit warnings.
            'phpunitWarning' => $failsOn('PhpunitWarning', true),
        ];
    }

    /**
     * Why the suite cannot run in this process at all, one reason each; empty when it can: an extension that requires
     * code coverage collection, which the shared process does not provide. Extensions in the configuration's
     * extensionsDirectory are loaded as PHPUnit loads them on every supported major, so they are no reason; one that
     * cannot be loaded is a test runner warning, as in PHPUnit's run. build() refuses a suite with a reason
     * (UnsupportedSuite) unless fallbackAll() leaves every test to the fallback run, where the project's own PHPUnit runs
     * the suite (see requiresCodeCoverage()).
     *
     * @return list<string>
     */
    public function wholeSuiteFallbackReasons(): array
    {
        return $this->wholeSuiteFallbackReasons;
    }

    /**
     * Whether an extension of the configuration requires code coverage collection: then PHPUnit 10.5 to 12 fail a run
     * with --no-coverage that writes no coverage report, so a fallback run asks for one of its own (FallbackCommand).
     */
    public function requiresCodeCoverage(): bool
    {
        return $this->requiresCodeCoverage;
    }

    /**
     * Ends the run as TextUI\TestRunner::run() ends it after the last test: emits TestRunner\ExecutionFinished and
     * TestRunner\Finished, silently, once per process and only after a build() started the run (otherwise nothing).
     * The process that built the suite calls it when all its tests ran (the record run; the mutation parent at its
     * end), never a forked child, which ends with its verdict. Test runner issues the extensions raise there are left
     * for runnerIssues().
     */
    public function finish(): void
    {
        if (!$this->runStarted || $this->runFinished) {
            return;
        }
        $this->runFinished = true;

        self::silently(static function (): void {
            EventFacade::emitter()->testRunnerExecutionFinished();
            EventFacade::emitter()->testRunnerFinished();
        });
    }

    /**
     * The seed of the random order of this process's builds (on PHPUnit 13 also of the random numbers PHPUnit seeds per
     * test), null when the configured order is not random; pass it to boot() of another process to get the same order.
     */
    public function randomSeed(): ?int
    {
        return $this->suiteFactory->randomSeed($this->configuration);
    }

    /**
     * Builds fresh test objects from the configuration, ordered and filtered as PHPUnit would. The first build() of
     * the process also starts the run: it emits the events TextUI\TestRunner::run() emits before the first test
     * (TestRunner\Started, TestSuite\Sorted where it sorts, TestRunner\ExecutionStarted), see SuiteFactory::order().
     * The fallback and excluded tests are left out (see fallbackTests(), excludedTests()): runClass() never runs them,
     * and a class with no other test is not in the result.
     *
     * @return array<class-string, list<string>> class => test ids in PHPUnit order
     * @throws UnsupportedSuite when the suite has a reason in wholeSuiteFallbackReasons(), unless fallbackAll() was called;
     *                          also when building the suite fails while such a reason is known
     * @throws BaselineFailed when PHPUnit warns about the configuration or the suite (an unreadable baseline, an
     *                        undeclared deprecation trigger, any test runner warning or deprecation emitted since the
     *                        last look, see runnerIssues()) and so fails every run; a refusal (UnsupportedSuite) wins
     */
    public function build(): array
    {
        // With every test in the fallback run, the shared process runs none of them.
        $unsupported = $this->fallbackAll === null ? $this->wholeSuiteFallbackReasons : [];

        return self::silently(function () use ($unsupported): array {
            $configuration = $this->configuration;
            $loaded = $this->loaded;
            $this->loaded = null;
            try {
                if ($loaded instanceof \Throwable) {
                    throw $loaded;
                }
                $suite = $loaded ?? $this->suiteFactory->load($configuration);

                // As the Application of PHPUnit 11 and 12 does once the suite is built, before TestRunner::run().
                // Deprecation triggers are new in PHPUnit 11; PHPUnit 10's configuration has none.
                if (!$this->triggersConfigured && method_exists($configuration->source(), 'deprecationTriggers')) {
                    $this->triggersConfigured = true;
                    $this->configureDeprecationTriggers();
                }

                $startRun = !$this->runStarted;
                $this->runStarted = true;
                $this->suiteFactory->order($configuration, $suite, $startRun);
            } catch (\Throwable $e) {
                // A suite can need what a refused feature provides to be built at all; then the refusal is the
                // answer, not the error it ends with.
                if ($unsupported !== []) {
                    throw new UnsupportedSuite($unsupported);
                }
                throw $e;
            }

            $this->classSuites = [];
            $tests = [];
            $this->excludedTests = [];
            $this->collectClassSuites($suite, $tests);
            if ($unsupported !== []) {
                throw new UnsupportedSuite($unsupported);
            }
            $issues = $this->runnerIssues();
            // PHPUnit runs no test of an empty suite, which fails its run under failOnEmptyTestSuite.
            if ($tests === [] && $this->excludedTests === [] && $this->failsOn['emptyTestSuite']) {
                $issues[] = 'No tests executed! (the configuration fails on an empty test suite)';
            }
            if ($issues !== []) {
                throw new BaselineFailed($issues);
            }

            $this->dependencies = $this->resolveDependencies($tests);
            $fallback = [];
            foreach ($tests as $class => $cases) {
                $fallback += FallbackTests::ofClass($class, $this->classSuites[$class], $cases, $configuration->processIsolation());
            }
            $order = array_merge(...array_values(array_map(array_keys(...), $tests)));
            foreach ($this->fallbackPatterns === [] ? [] : $order as $id) {
                // A test id is Class::method, followed by " with data set ..." for a data set; a class or method name has
                // no space.
                $name = explode(' ', $id, 2)[0];
                foreach ($this->fallbackPatterns as $pattern) {
                    if (!isset($fallback[$id]) && preg_match($pattern, $name) === 1) {
                        $fallback[$id] = FallbackTests::SELECTED;
                    }
                }
            }
            $this->fallbackTests = FallbackTests::withDependents($fallback, $order, $this->dependencies);
            if ($this->fallbackAll !== null) {
                $this->fallbackTests += array_fill_keys($order, $this->fallbackAll);
                // In PHPUnit order.
                $this->fallbackTests = array_replace(array_fill_keys($order, ''), $this->fallbackTests);
            }
            $this->stoppedAtBuild = TestResultFacade::shouldStop();

            // Only the shared tests are left in the class suites; a class with none is dropped.
            $shared = [];
            foreach ($tests as $class => $cases) {
                $keep = array_diff_key($cases, $this->fallbackTests);
                if ($keep === []) {
                    unset($this->classSuites[$class]);
                    continue;
                }
                if (count($keep) < count($cases)) {
                    self::narrow($this->classSuites[$class], $keep);
                }
                $shared[$class] = array_keys($keep);
            }

            return $shared;
        });
    }

    /**
     * Makes every later build() leave every test to the fallback run: a test the shared process would run gets $reason,
     * one it cannot run keeps its own (see fallbackTests()).
     */
    public function fallbackAll(string $reason): void
    {
        $this->fallbackAll = $reason;
    }

    /**
     * Makes every later build() leave to the fallback run each test whose Class::method (without its data set) one of
     * $patterns matches, with the reason FallbackTests::SELECTED (a test it cannot run keeps its own), and the tests that
     * depend on them.
     *
     * @param list<string> $patterns regular expressions with their delimiters, valid for preg_match()
     */
    public function fallbackMatching(array $patterns): void
    {
        $this->fallbackPatterns = $patterns;
    }

    /**
     * The tests of the last build() the shared process does not run: they run through the project's own PHPUnit, in a
     * process of their own (a fallback run). Each with its reason, one of the FallbackTests constants: process
     * isolation, #[Repeat] or #[Retry] on PHPUnit 13, a match of fallbackMatching(), or a dependency on such a test;
     * after fallbackAll() every other test too, with the reason given there.
     *
     * @return array<string, string> test id => reason, in PHPUnit order
     */
    public function fallbackTests(): array
    {
        return $this->fallbackTests;
    }

    /**
     * The tests of the last build() that take no part in mutation testing, by file, with the reason: PHPT tests
     * (FallbackTests::PHPT).
     *
     * @return array<string, string> file => reason, in PHPUnit order
     */
    public function excludedTests(): array
    {
        return $this->excludedTests;
    }

    /** The major version of the project's PHPUnit. */
    public function major(): int
    {
        return $this->major;
    }

    /**
     * Tests with at least one dependency, as of the last build().
     *
     * @return array<string, list<string>> test id => ids it depends on (transitively), in PHPUnit order
     */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /**
     * Runs tests of one class including its class-level hooks. Every selected test gets exactly
     * one $onStart and one $onEnd call; tests a failing setUpBeforeClass kept from running end as Fail.
     * Of a whole class (null), tests PHPUnit never ran end as Skipped; tests chosen by name must run
     * unless a class-level failure or skip explains it, or a test run since the last build() made PHPUnit
     * stop (a stopOn* setting), in which case the rest end as Skipped; otherwise a LogicException is thrown.
     * An empty $only runs nothing, not even the class-level hooks. A class can run once per build().
     *
     * @param list<string>|null $only null = all
     * @param callable(string $testId): void $onStart
     * @param callable(string $testId, Outcome $o, float $ms): void $onEnd
     * @return bool false when a class-level hook errored (setUpBeforeClass, tearDownAfterClass,
     *              #[BeforeClass], #[AfterClass]); the caller must treat that as a failure even
     *              when every test passed
     */
    public function runClass(string $class, ?array $only, callable $onStart, callable $onEnd): bool
    {
        $suite = $this->classSuites[$class] ?? throw new InvalidArgumentException(sprintf(
            'Class %s is not in the last build() or has already run; call build() again.',
            $class,
        ));
        unset($this->classSuites[$class]);

        $selected = [];
        foreach (self::testCasesOf($suite) as $id => $test) {
            if ($only === null || in_array($id, $only, true)) {
                $selected[$test->valueObjectForEvents()->id()] = $id;
            }
        }

        $unknown = array_diff($only ?? [], $selected);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown tests of %s: %s', $class, implode(', ', $unknown)));
        }

        if ($only !== null) {
            self::narrow($suite, array_flip($selected));
        }

        $this->run = ['class' => $class, 'ids' => $selected, 'onStart' => $onStart(...), 'onEnd' => $onEnd(...)];
        $this->reported = [];
        $this->classOutcome = null;
        $this->classHookErrored = false;

        try {
            self::silently(function () use ($suite, $selected, $only): void {
                $suite->run();
                $this->endCurrent();

                $silent = array_values(array_filter($selected, fn (string $id): bool => !isset($this->reported[$id])));
                // Tests chosen by name must run, unless a test run since the last build() met a stopOn*
                // setting: PHPUnit then stops as it would on its own, and the tests that ran decide.
                // A stop already met before the build (in an earlier run of this process, the warm-up)
                // would decide by something other than these tests, so reporting them as skipped would hide it.
                if ($only !== null && $this->classOutcome === null && $silent !== []
                    && ($this->stoppedAtBuild || !TestResultFacade::shouldStop())) {
                    throw new LogicException(sprintf(
                        $this->stoppedAtBuild
                            ? 'PHPUnit did not run %s: a stopOn* setting was already met in an earlier run'
                                . ' of this process (the warm-up; --no-warm avoids it)'
                            : 'PHPUnit did not run %s, and no class-level hook, skip or stopOn* setting explains it',
                        implode(', ', $silent),
                    ));
                }
                foreach ($silent as $id) {
                    ($this->run['onStart'])($id);
                    ($this->run['onEnd'])($id, $this->classOutcome ?? Outcome::Skipped, 0.0);
                }
            });

            return !$this->classHookErrored;
        } finally {
            $this->run = null;
            $this->current = null;
        }
    }

    private function subscribe(): void
    {
        $on = $this->onTestEvent(...);
        $facade = EventFacade::instance();

        $facade->registerSubscriber(new class ($on) implements PreparationStartedSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(PreparationStarted $event): void { ($this->on)('start', $event->test()); }
        });
        $facade->registerSubscriber(new class ($on) implements FailedSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(Failed $event): void { ($this->on)('fail', $event->test()); }
        });
        $facade->registerSubscriber(new class ($on) implements ErroredSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(Errored $event): void { ($this->on)('fail', $event->test()); }
        });
        $phpunitError = $this->onPhpunitError(...);
        $facade->registerSubscriber(new class ($phpunitError) implements PhpunitErrorTriggeredSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(PhpunitErrorTriggered $event): void { ($this->on)($event); }
        });

        // A skipped or incomplete test is also an issue when the configuration fails on it.
        $issue = $this->onIssue(...);
        $facade->registerSubscriber(new class ($on, $issue) implements SkippedSubscriber {
            public function __construct(private readonly Closure $on, private readonly Closure $issue) {}
            public function notify(Skipped $event): void { ($this->on)('skip', $event->test()); ($this->issue)('skipped', $event->test()); }
        });
        $facade->registerSubscriber(new class ($on, $issue) implements MarkedIncompleteSubscriber {
            public function __construct(private readonly Closure $on, private readonly Closure $issue) {}
            public function notify(MarkedIncomplete $event): void { ($this->on)('skip', $event->test()); ($this->issue)('incomplete', $event->test()); }
        });
        $facade->registerSubscriber(new class ($issue) implements ConsideredRiskySubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(ConsideredRisky $event): void { ($this->issue)('risky', $event->test()); }
        });
        $facade->registerSubscriber(new class ($issue) implements PhpWarningTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(PhpWarningTriggered $event): void { ($this->issue)('warning', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements WarningTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(WarningTriggered $event): void { ($this->issue)('warning', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements PhpDeprecationTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(PhpDeprecationTriggered $event): void { ($this->issue)('deprecation', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements DeprecationTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(DeprecationTriggered $event): void { ($this->issue)('deprecation', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements PhpNoticeTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(PhpNoticeTriggered $event): void { ($this->issue)('notice', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements NoticeTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(NoticeTriggered $event): void { ($this->issue)('notice', $event->test(), $event); }
        });
        $facade->registerSubscriber(new class ($issue) implements PhpunitWarningTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(PhpunitWarningTriggered $event): void
            {
                // #[IgnorePhpunitWarnings] (PHPUnit 12) drops the warning from PHPUnit's result.
                if (!(method_exists($event, 'ignoredByTest') && $event->ignoredByTest())) {
                    ($this->issue)('phpunitWarning', $event->test());
                }
            }
        });
        $facade->registerSubscriber(new class ($issue) implements PhpunitDeprecationTriggeredSubscriber {
            public function __construct(private readonly Closure $issue) {}
            public function notify(PhpunitDeprecationTriggered $event): void { ($this->issue)('phpunitDeprecation', $event->test()); }
        });
        // PHPUnit notices are new in PHPUnit 12; declaring the subscriber where its interface is missing would be fatal.
        if (interface_exists(PhpunitNoticeTriggeredSubscriber::class)) {
            $facade->registerSubscriber(new class ($issue) implements PhpunitNoticeTriggeredSubscriber {
                public function __construct(private readonly Closure $issue) {}
                public function notify(PhpunitNoticeTriggered $event): void { ($this->issue)('phpunitNotice', $event->test()); }
            });
        }
        $facade->registerSubscriber(new class ($on) implements FinishedSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(Finished $event): void { ($this->on)('finish', $event->test()); }
        });

        $onClass = $this->onClassEvent(...);
        $facade->registerSubscriber(new class ($onClass) implements BeforeFirstTestMethodErroredSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(BeforeFirstTestMethodErrored $event): void { ($this->on)($event->testClassName(), 'beforeErrored'); }
        });
        $facade->registerSubscriber(new class ($onClass) implements AfterLastTestMethodErroredSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(AfterLastTestMethodErrored $event): void { ($this->on)($event->testClassName(), 'afterErrored'); }
        });
        $facade->registerSubscriber(new class ($onClass) implements SuiteSkippedSubscriber {
            public function __construct(private readonly Closure $on) {}
            public function notify(SuiteSkipped $event): void { ($this->on)($event->testSuite()->name(), 'skipped'); }
        });
    }

    /**
     * Notes an issue of a test when it makes the run fail. Warnings, notices and deprecations pass
     * PHPUnit's own filter first (suppressed with @, outside the source when restricted, ignored by
     * a test), and those in the baseline never count, as in PHPUnit's result.
     */
    private function onIssue(string $kind, TestValue $test, ?object $event = null): void
    {
        if ($kind === 'deprecation' && $event !== null) {
            $kind = $this->deprecationKind($event);
        }
        if (!$this->failsOn[$kind]) {
            return;
        }
        if ($event !== null) {
            if ($event->ignoredByBaseline()) {
                return;
            }
            if (!($this->issueFilter !== null ? $this->issueFilter->shouldBeProcessed($event) : $this->countsOnPhpunit10($event))) {
                return;
            }
        }

        $this->onTestEvent('warn', $test);
    }

    /**
     * The failsOn kind of a deprecation event: on PHPUnit 13 by what triggered it (self, direct, indirect), as its
     * result collector counts it; 'deprecation' when the trigger is unknown, and on older majors.
     */
    private function deprecationKind(object $event): string
    {
        if ($this->major < 13) {
            return 'deprecation';
        }
        $trigger = $event->trigger();

        return match (true) {
            $trigger->isSelf() => 'selfDeprecation',
            $trigger->isDirect() => 'directDeprecation',
            $trigger->isIndirect() => 'indirectDeprecation',
            default => 'deprecation',
        };
    }

    /**
     * Whether PHPUnit 10, which has no IssueFilter, counts the issue: its result collector drops a deprecation the
     * test ignores, an issue suppressed with @ unless the suppression of its kind is ignored, and an issue outside
     * the source when issues of its kind are restricted to it.
     */
    private function countsOnPhpunit10(object $event): bool
    {
        $source = $this->configuration->source();
        [$suppressionIgnored, $restricted] = match (true) {
            $event instanceof DeprecationTriggered => [$source->ignoreSuppressionOfDeprecations(), $source->restrictDeprecations()],
            $event instanceof PhpDeprecationTriggered => [$source->ignoreSuppressionOfPhpDeprecations(), $source->restrictDeprecations()],
            $event instanceof NoticeTriggered => [$source->ignoreSuppressionOfNotices(), $source->restrictNotices()],
            $event instanceof PhpNoticeTriggered => [$source->ignoreSuppressionOfPhpNotices(), $source->restrictNotices()],
            $event instanceof WarningTriggered => [$source->ignoreSuppressionOfWarnings(), $source->restrictWarnings()],
            $event instanceof PhpWarningTriggered => [$source->ignoreSuppressionOfPhpWarnings(), $source->restrictWarnings()],
        };

        return !(($event instanceof DeprecationTriggered || $event instanceof PhpDeprecationTriggered) && $event->ignoredByTest())
            && ($suppressionIgnored || !$event->wasSuppressed())
            && (!$restricted || SourceFilter::instance()->includes($event->file()));
    }

    /**
     * A PHPUnit error of a running test fails it. One raised while the suite is built (an invalid data provider, on
     * PHPUnit 13 an invalid attribute: the test is dropped or errored) fails PHPUnit's run, so it is kept for the
     * build() that raised it, see runnerIssues().
     */
    private function onPhpunitError(PhpunitErrorTriggered $event): void
    {
        if ($this->run !== null) {
            $this->onTestEvent('fail', $event->test());

            return;
        }
        // PHPUnit's message ends with the trace of the exception (file:line lines), which its output does not show.
        $message = preg_replace('/(?:\n[^\n]+:\d+)+$/', '', trim($event->message()));
        $this->buildErrors[] = sprintf('PHPUnit error in %s: %s', $event->test()->id(), $message);
    }

    /** @param 'start'|'fail'|'skip'|'warn'|'finish' $kind 'warn' is any issue that fails the run */
    private function onTestEvent(string $kind, TestValue $test): void
    {
        $id = $this->run['ids'][$test->id()] ?? null;
        if ($id === null || isset($this->reported[$id])) {
            return;
        }

        // Tests skipped for a missing dependency or failing in setUp() never emit Finished,
        // so a test ends when the next one shows up or when the class is done.
        if ($id !== $this->current) {
            $this->endCurrent();
            $this->current = $id;
            $this->currentStartedAt = hrtime(true) / 1e6;
            $this->currentFailed = $this->currentSkipped = $this->currentWarned = false;
            ($this->run['onStart'])($id);
        }

        match ($kind) {
            'start' => null,
            'fail' => $this->currentFailed = true,
            'skip' => $this->currentSkipped = true,
            'warn' => $this->currentWarned = true,
            'finish' => $this->endCurrent(),
        };
    }

    /** @param 'beforeErrored'|'afterErrored'|'skipped' $kind */
    private function onClassEvent(string $class, string $kind): void
    {
        if ($this->run === null || $class !== $this->run['class']) {
            return;
        }

        match ($kind) {
            'beforeErrored' => [$this->classOutcome, $this->classHookErrored] = [Outcome::Fail, true],
            'afterErrored' => $this->classHookErrored = true,
            'skipped' => $this->classOutcome = Outcome::Skipped,
        };
    }

    private function endCurrent(): void
    {
        if ($this->current === null) {
            return;
        }

        $id = $this->current;
        $this->current = null;
        $this->reported[$id] = true;

        $outcome = match (true) {
            $this->currentFailed => Outcome::Fail,
            // An issue fails the run even when the test was skipped after it.
            $this->currentWarned => Outcome::Warned,
            $this->currentSkipped => Outcome::Skipped,
            default => Outcome::Pass,
        };

        ($this->run['onEnd'])($id, $outcome, hrtime(true) / 1e6 - $this->currentStartedAt);
    }

    /**
     * Collects the class suites into classSuites and their test cases into $tests, the PHPT tests into excludedTests.
     *
     * @param array<class-string, array<string, TestCase>> $tests
     */
    private function collectClassSuites(TestSuite $suite, array &$tests): void
    {
        foreach ($suite as $test) {
            if (!$test instanceof TestSuite) {
                $file = FallbackTests::phptFile($test);
                if ($file === null) {
                    throw new UnsupportedSuite([sprintf('the test %s, which is neither a test case nor a PHPT test', $test::class)]);
                }
                $this->excludedTests[$file] = FallbackTests::PHPT;
                continue;
            }

            if (!$test->isForTestClass()) {
                $this->collectClassSuites($test, $tests);
                continue;
            }

            $class = $test->name();
            if (isset($this->classSuites[$class])) {
                continue; // the class is listed by more than one <testsuite>
            }

            $this->classSuites[$class] = $test;
            $tests[$class] = self::testCasesOf($test);
        }
    }

    /** @return array<string, TestCase> test id => test, in run order */
    private static function testCasesOf(TestSuite $suite): array
    {
        $cases = [];
        foreach ($suite as $test) {
            if ($test instanceof TestSuite) {
                $cases += self::testCasesOf($test);
            } elseif ($test instanceof TestCase) {
                $cases[self::idOf($test)] = $test;
            }
        }

        return $cases;
    }

    private static function idOf(TestCase $test): string
    {
        return $test::class . '::' . $test->nameWithDataSet();
    }

    /** Keeps only the wanted tests, in their original order, dropping emptied data-provider suites. */
    private static function narrow(TestSuite $suite, array $wanted): void
    {
        $kept = [];
        foreach ($suite as $test) {
            if ($test instanceof TestSuite) {
                self::narrow($test, $wanted);
                if (!$test->isEmpty()) {
                    $kept[] = $test;
                }
            } elseif ($test instanceof TestCase && isset($wanted[self::idOf($test)])) {
                $kept[] = $test;
            }
        }

        $suite->setTests($kept);
    }

    /**
     * @param array<class-string, array<string, TestCase>> $tests
     * @return array<string, list<string>>
     */
    private function resolveDependencies(array $tests): array
    {
        $position = [];
        $byMethod = [];
        $direct = [];

        foreach ($tests as $class => $cases) {
            foreach ($cases as $id => $test) {
                $position[$id] = count($position);
                $byMethod[$class . '::' . $test->name()][] = $id;
            }
        }

        foreach ($tests as $cases) {
            foreach ($cases as $id => $test) {
                foreach ($test->requires() as $dependency) {
                    if (!$dependency->isValid()) {
                        continue;
                    }

                    $targets = $dependency->targetIsClass()
                        ? array_keys($tests[$dependency->getTargetClassName()] ?? [])
                        : $byMethod[$dependency->getTarget()] ?? [];

                    foreach ($targets as $target) {
                        $direct[$id][$target] = true;
                    }
                }
            }
        }

        $resolved = [];
        foreach (array_keys($direct) as $id) {
            $seen = [];
            $stack = array_keys($direct[$id]);
            while ($stack !== []) {
                $target = array_pop($stack);
                if ($target === $id || isset($seen[$target])) {
                    continue;
                }
                $seen[$target] = true;
                array_push($stack, ...array_keys($direct[$target] ?? []));
            }

            $ids = array_keys($seen);
            usort($ids, static fn (string $a, string $b): int => $position[$a] <=> $position[$b]);
            $resolved[$id] = $ids;
        }

        return $resolved;
    }

    /**
     * Runs $fn with everything it prints discarded, including buffers it leaves open
     * and output flushed if the process exits midway.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private static function silently(callable $fn): mixed
    {
        ob_start(static fn (): string => '');
        $level = ob_get_level();

        try {
            return $fn();
        } finally {
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
        }
    }
}
