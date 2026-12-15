<?php
declare(strict_types=1);

namespace Flownative\Sentry;

/*
 * This file is part of the Flownative.Sentry package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use ErrorException;
use Flownative\Sentry\Context\UserContext;
use Flownative\Sentry\Context\UserContextServiceInterface;
use Flownative\Sentry\Context\WithExtraDataInterface;
use Flownative\Sentry\Exception\InvalidConfigurationException;
use Flownative\Sentry\Log\CaptureResult;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Core\Bootstrap;
use Neos\Flow\Error\WithReferenceCodeInterface;
use Neos\Flow\Log\Utility\LogEnvironment;
use Neos\Flow\Package\Exception\UnknownPackageException;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Session\Session;
use Neos\Flow\Session\SessionManagerInterface;
use Neos\Flow\Utility\Environment;
use Neos\Utility\Arrays;
use Psr\Log\LoggerInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\Frame;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\Stacktrace;
use Sentry\StacktraceBuilder;
use Sentry\State\Scope;
use Sentry\UserDataBag;
use Throwable;

/**
 * @Flow\Scope("singleton")
 */
class SentryClient
{
    /**
     * SDK options which must not be set via the sdkOptions passthrough, either
     * because the package composes them itself or because they cannot be
     * expressed in YAML.
     */
    private const RESERVED_SDK_OPTIONS = [
        'before_send',
        'before_send_transaction',
        'before_send_check_in',
        'before_send_log',
        'before_send_metrics',
        'ignore_exceptions',
        'integrations',
        'default_integrations',
    ];

    protected string $dsn;
    protected string $environment;
    protected string $release;

    protected float $sampleRate = 1;
    protected float $tracesSampleRate = 0;
    protected int $errorLevel;
    protected array $excludeExceptionTypes = [];
    protected array $excludeExceptionMessagePatterns = [];
    protected array $excludeExceptionCodes = [];
    protected array $excludeExceptionFilePathPrefixesByErrorLevel = [];
    protected array $unknownErrorLevels = [];
    protected array $sdkOptions = [];
    protected array $redactedTypes = [];
    protected ?RepresentationSerializer $representationSerializer = null;
    protected ?StacktraceBuilder $stacktraceBuilder = null;
    protected bool $attachSessionTag = true;
    protected bool $attachProcessInfo = true;
    protected bool $captureStacktraceVariables = true;
    protected string $userContextMode = 'service';
    private bool $eventPassedFilters = false;

    /**
     * @Flow\Inject
     * @var UserContextServiceInterface
     */
    protected $userContextService;

    /**
     * @Flow\Inject
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @Flow\Inject(lazy=false)
     * @var SessionManagerInterface
     */
    protected $sessionManager;

    /**
     * @Flow\Inject
     * @var PackageManager
     */
    protected $packageManager;

    public function __construct(array $settings = [])
    {
        // Try to set from environment variables – this allows for very early use.
        // If not set, the results will be empty strings. See injectSettings() below.
        $this->dsn = (string)getenv('SENTRY_DSN');
        $this->environment = (string)getenv('SENTRY_ENVIRONMENT');
        $this->release = (string)getenv('SENTRY_RELEASE');

        if (!empty($settings)) {
            $this->injectSettings($settings);
        }
    }

    public function injectSettings(array $settings): void
    {
        // Override from configuration, if available — else fall back to settings
        // set from environment variables.
        $this->dsn = $settings['dsn'] ?: $this->dsn;
        $this->environment = $settings['environment'] ?: $this->environment;
        $this->release = $settings['release'] ?: $this->release;

        $this->sampleRate = (float)($settings['sampleRate'] ?? 1);
        $this->tracesSampleRate = (float)($settings['tracesSampleRate'] ?? 0);
        $this->excludeExceptionTypes = $settings['capture']['excludeExceptionTypes'] ?? [];
        $this->excludeExceptionMessagePatterns = $settings['capture']['excludeExceptionMessagePatterns'] ?? [];
        $this->excludeExceptionCodes = $settings['capture']['excludeExceptionCodes'] ?? [];
        $this->errorLevel = $settings['errorLevel'] ?? error_reporting();

        $this->excludeExceptionFilePathPrefixesByErrorLevel = [];
        $this->unknownErrorLevels = [];
        foreach ($settings['capture']['excludeExceptionFilePathPrefixesByErrorLevel'] ?? [] as $levelMask => $pathPrefixes) {
            $mask = $this->resolveErrorLevelMask($levelMask);
            $this->excludeExceptionFilePathPrefixesByErrorLevel[$mask] = array_merge(
                $this->excludeExceptionFilePathPrefixesByErrorLevel[$mask] ?? [],
                (array)$pathPrefixes
            );
        }
        $this->sdkOptions = $this->validateSdkOptions($settings['sdkOptions'] ?? []);
        $this->redactedTypes = array_keys(array_filter($settings['redaction']['types'] ?? []));
        $this->attachSessionTag = (bool)($settings['attachSessionTag'] ?? true);
        $this->attachProcessInfo = (bool)($settings['attachProcessInfo'] ?? true);
        $this->captureStacktraceVariables = (bool)($settings['captureStacktraceVariables'] ?? true);
        $this->userContextMode = $settings['userContext'] ?? 'service';
        if (!in_array($this->userContextMode, ['service', 'username', 'sha1', 'none'], true)) {
            throw new InvalidConfigurationException(
                sprintf('Flownative.Sentry.userContext must be one of "service", "username", "sha1" or "none", got "%s"', $this->userContextMode),
                1755264003
            );
        }
    }

    public function initializeObject(): void
    {
        if (empty($this->dsn)) {
            return;
        }

        $this->representationSerializer = new RepresentationSerializer(
            new Options([])
        );
        $this->representationSerializer->setSerializeAllObjects(true);
        $this->representationSerializer->setRedactedTypes($this->redactedTypes);
        $this->warnAboutUnknownRedactedTypes();
        $this->warnAboutUnknownErrorLevels();
        $this->stacktraceBuilder = new StacktraceBuilder(
            new Options([]),
            $this->representationSerializer
        );

        $inAppExclude = [
            FLOW_PATH_ROOT . '/Packages/Application/Flownative.Sentry/Classes/',
            FLOW_PATH_ROOT . '/Packages/Framework/Neos.Flow/Classes/Aop/',
            FLOW_PATH_ROOT . '/Packages/Framework/Neos.Flow/Classes/Error/',
            FLOW_PATH_ROOT . '/Packages/Framework/Neos.Flow/Classes/Log/',
            FLOW_PATH_ROOT . '/Packages/Libraries/neos/flow-log/'
        ];
        if (isset($this->sdkOptions['in_app_exclude'])) {
            $inAppExclude = array_unique(array_merge($inAppExclude, (array)$this->sdkOptions['in_app_exclude']));
        }

        \Sentry\init([
            'dsn' => $this->dsn,
            'environment' => $this->environment,
            'release' => $this->release,
            'sample_rate' => $this->sampleRate,
            'traces_sample_rate' => $this->tracesSampleRate,
            'ignore_exceptions' => array_keys(array_filter($this->excludeExceptionTypes)),
            'in_app_exclude' => $inAppExclude,
            'attach_stacktrace' => true,
            'error_types' => $this->errorLevel,
            'before_send' => function (Event $event, ?EventHint $hint): ?Event {
                $hasThrowableAndShouldSkip = $hint?->exception && $this->shouldExcludeException($hint->exception);
                if ($hasThrowableAndShouldSkip) {
                    return null;
                }
                $this->eventPassedFilters = true;

                return $this->minimizeEvent($this->representationSerializer->redactEvent($event));
            },
            'before_send_transaction' => fn (Event $event): Event => $this->minimizeEvent($this->representationSerializer->redactEvent($event)),
        ] + $this->sdkOptions);

        $client = SentrySdk::getCurrentHub()->getClient();
        if (!$client) {
            return;
        }
        $this->setTags();
    }

    private function warnAboutUnknownRedactedTypes(): void
    {
        try {
            foreach ($this->representationSerializer->unknownRedactedTypes() as $type) {
                $this->logger->warning(sprintf('Flownative.Sentry.redaction.types names "%s", which is no class or interface, so its objects are not redacted', $type), LogEnvironment::fromMethodName(__METHOD__));
            }
        } catch (\Throwable) {
            // A logger that is not ready yet must not keep errors from being reported.
        }
    }

    private function warnAboutUnknownErrorLevels(): void
    {
        try {
            foreach ($this->unknownErrorLevels as $errorLevel) {
                $this->logger->warning(sprintf('Flownative.Sentry.capture.excludeExceptionFilePathPrefixesByErrorLevel names "%s", which is no PHP error level, so it excludes nothing', $errorLevel), LogEnvironment::fromMethodName(__METHOD__));
            }
        } catch (\Throwable) {
            // A logger that is not ready yet must not keep errors from being reported.
        }
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function validateSdkOptions(mixed $sdkOptions): array
    {
        if (!is_array($sdkOptions)) {
            throw new InvalidConfigurationException(
                'Flownative.Sentry.sdkOptions must be an array of Sentry SDK options',
                1755264001
            );
        }
        foreach (self::RESERVED_SDK_OPTIONS as $reservedOption) {
            if (array_key_exists($reservedOption, $sdkOptions)) {
                throw new InvalidConfigurationException(
                    sprintf(
                        'The Sentry SDK option "%s" cannot be set via Flownative.Sentry.sdkOptions.%s because it is managed by this package',
                        $reservedOption,
                        $reservedOption
                    ),
                    1755264002
                );
            }
        }
        return $sdkOptions;
    }

    private function setTags(): void
    {
        $flowVersion = '';
        if ($this->packageManager) {
            try {
                $flowPackage = $this->packageManager->getPackage('Neos.Flow');
                $flowVersion = $flowPackage->getInstalledVersion();
            } catch (UnknownPackageException) {
            }
        }
        if (empty($flowVersion)) {
            $flowVersion = FLOW_VERSION_BRANCH;
        }

        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope) use ($flowVersion): void {
            $scope->setTag('flow_version', $flowVersion);
            $scope->setTag('flow_context', (string)Bootstrap::$staticObjectManager->get(Environment::class)->getContext());
        });
    }

    public function getOptions(): Options
    {
        if ($client = SentrySdk::getCurrentHub()->getClient()) {
            return $client->getOptions();
        }
        return new Options();
    }

    public function captureThrowable(Throwable $throwable, array $extraData = [], array $tags = []): CaptureResult
    {
        if (empty($this->dsn)) {
            return new CaptureResult(
                false,
                'Failed capturing throwable, because no Sentry DSN was set. Please check your settings.',
                ''
            );
        }

        if ($this->shouldExcludeException($throwable)) {
            return new CaptureResult(
                true,
                'Skipped, excluded by configuration.',
                ''
            );
        }

        if ($throwable instanceof WithReferenceCodeInterface) {
            $extraData['Reference Code'] = $throwable->getReferenceCode();
        }
        if ($throwable instanceof WithExtraDataInterface) {
            $extraData = Arrays::arrayMergeRecursiveOverrule($extraData, $throwable->getExtraData());
        }

        if ($this->attachProcessInfo) {
            $extraData['PHP Process Inode'] = getmyinode();
            $extraData['PHP Process PID'] = getmypid();
            $extraData['PHP Process UID'] = getmyuid();
            $extraData['PHP Process GID'] = getmygid();
            $extraData['PHP Process User'] = get_current_user();
        }

        $tags['exception_code'] = (string)$throwable->getCode();

        $event = Event::createEvent();
        $this->addThrowableToEvent($throwable, $event);

        $sentryEventId = null;
        $this->eventPassedFilters = false;
        SentrySdk::getCurrentHub()->withScope(function (Scope $scope) use ($event, $extraData, $tags, &$sentryEventId): void {
            $this->applyCaptureScope($scope, $extraData, $tags);
            $sentryEventId = SentrySdk::getCurrentHub()->captureEvent($event);
        });

        // Without an ID, an event the SDK did not filter or sample away was not delivered.
        $delivered = $sentryEventId !== null || !$this->eventPassedFilters;

        return new CaptureResult(
            $delivered,
            $delivered ? '' : 'Failed sending the event to Sentry.',
            (string)$sentryEventId
        );
    }

    public function captureMessage(string $message, Severity $severity, array $extraData = [], array $tags = []): CaptureResult
    {
        if (empty($this->dsn)) {
            return new CaptureResult(
                false,
                'Failed capturing message, because no Sentry DSN was set. Please check your settings.',
                ''
            );
        }

        $eventHint = EventHint::fromArray([
            'stacktrace' => $this->prepareStacktrace(null)
        ]);

        $sentryEventId = null;
        SentrySdk::getCurrentHub()->withScope(function (Scope $scope) use ($message, $severity, $eventHint, $extraData, $tags, &$sentryEventId): void {
            $this->applyCaptureScope($scope, $extraData, $tags);
            $sentryEventId = SentrySdk::getCurrentHub()->captureMessage($message, $severity, $eventHint);
        });

        return new CaptureResult(
            true,
            $message,
            (string)$sentryEventId
        );
    }

    private function shouldExcludeException(Throwable $throwable): bool
    {
        $excludedExceptionTypes = array_keys(array_filter($this->excludeExceptionTypes));
        if (in_array(get_class($throwable), $excludedExceptionTypes, true)) {
            return true;
        }

        if (in_array($throwable->getCode(), $this->excludeExceptionCodes, true)) {
            return true;
        }

        if ($this->isExcludedByErrorLevelAndFilePath($throwable)) {
            return true;
        }

        $message = $throwable->getMessage();
        if (array_reduce(
            $this->excludeExceptionMessagePatterns,
            static function(bool $carry, string $pattern) use ($message) {
                return $carry || preg_match($pattern, $message) === 1;
            },
            false
        )) {
            return true;
        }

        return false;
    }

    /**
     * Only an ErrorException carries an error level. Any other throwable is never
     * excluded here, or configuring E_ERROR would hide every exception of a path.
     */
    private function isExcludedByErrorLevelAndFilePath(Throwable $throwable): bool
    {
        if (!$throwable instanceof ErrorException) {
            return false;
        }

        $severity = $throwable->getSeverity();
        $filePath = $throwable->getFile();
        foreach ($this->excludeExceptionFilePathPrefixesByErrorLevel as $errorLevelMask => $pathPrefixes) {
            if (($severity & $errorLevelMask) === 0) {
                continue;
            }
            foreach ($pathPrefixes as $pathPrefix) {
                $pathPrefix = preg_replace('#^(\./|/)+#', '', $pathPrefix);
                if ($pathPrefix !== '' && str_starts_with($filePath, FLOW_PATH_ROOT . $pathPrefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A YAML key arrives as a string of level names, or as an integer if written as
     * a number, which is then taken as the mask itself.
     */
    private function resolveErrorLevelMask(int|string $errorLevels): int
    {
        if (is_int($errorLevels)) {
            if ($errorLevels > 0) {
                return $errorLevels;
            }
            $this->unknownErrorLevels[] = (string)$errorLevels;
            return 0;
        }

        $mask = 0;
        foreach (explode('|', $errorLevels) as $constantName) {
            $constantName = trim($constantName);
            if (str_starts_with($constantName, 'E_') && defined($constantName) && is_int(constant($constantName))) {
                $mask |= constant($constantName);
            } else {
                $this->unknownErrorLevels[] = $constantName;
            }
        }
        return $mask;
    }

    /**
     * Applies per-event data to a capture-local scope. Called inside withScope()
     * so that nothing of this leaks into subsequent events of the same process
     * (long-running CLI workers would otherwise accumulate stale data).
     */
    private function applyCaptureScope(Scope $scope, array $extraData, array $tags): void
    {
        foreach ($extraData as $extraDataKey => $extraDataValue) {
            $scope->setExtra($extraDataKey, $extraDataValue);
        }
        foreach ($tags as $tagKey => $tagValue) {
            $scope->setTag($tagKey, $tagValue);
        }

        $currentSession = $this->attachSessionTag ? $this->sessionManager?->getCurrentSession() : null;
        if ($currentSession instanceof Session && $currentSession->isStarted()) {
            $scope->setTag('flow_session_sha1', sha1($currentSession->getId()));
        }

        if ($this->userContextMode === 'none') {
            $scope->removeUser();
            return;
        }

        $securityContext = Bootstrap::$staticObjectManager->get(SecurityContext::class);
        if ($securityContext instanceof SecurityContext && $securityContext->isInitialized()) {
            $userContext = $this->userContextService->getUserContext($securityContext);
        } else {
            $userContext = new UserContext();
        }

        if ($this->userContextMode === 'service') {
            $scope->setUser($userContext->toArray());
            return;
        }
        // Scope::setUser() merges into an inherited user; hashing happens once, in minimizeEvent()
        $scope->removeUser();
        $scope->setUser(['username' => (string)$userContext->getUsername()]);
    }

    /**
     * Applied to every outgoing event, as the SDK's listeners and direct SDK
     * captures bypass captureThrowable() and captureMessage().
     */
    private function minimizeEvent(Event $event): Event
    {
        if ($this->userContextMode !== 'service') {
            // The event shares its user object with the scope, so it is replaced, not changed
            $username = (string)$event->getUser()?->getUsername();
            $event->setUser($this->userContextMode === 'none' || $username === ''
                ? null
                : new UserDataBag(null, null, null, $this->userContextMode === 'sha1' ? sha1($username) : $username));
        }
        if (!$this->captureStacktraceVariables) {
            $stacktraces = [$event->getStacktrace()];
            foreach ($event->getExceptions() as $exceptionDataBag) {
                $stacktraces[] = $exceptionDataBag->getStacktrace();
            }
            foreach ($stacktraces as $stacktrace) {
                foreach ($stacktrace?->getFrames() ?? [] as $frame) {
                    $frame->setVars([]);
                }
            }
        }
        return $event;
    }

    private function renderCleanPathAndFilename(string $rawPathAndFilename): string
    {
        if (preg_match('#Flow_Object_Classes/\w+.php$#', $rawPathAndFilename) !== 1) {
            return $rawPathAndFilename;
        }
        if (!file_exists($rawPathAndFilename)) {
            return $rawPathAndFilename;
        }
        $classProxyFile = file_get_contents($rawPathAndFilename);
        if ($classProxyFile === false) {
            return $rawPathAndFilename;
        }
        if (preg_match('@# PathAndFilename: ([/\w.]+\.php)@', $classProxyFile, $matches) !== 1) {
            return $rawPathAndFilename;
        }
        return str_replace(['_', FLOW_PATH_ROOT], '/', $matches[1]);
    }

    private function prepareStacktrace(?Throwable $throwable): ?Stacktrace
    {
        if ($this->stacktraceBuilder === null) {
            return null;
        }

        if ($throwable) {
            $stacktrace = $this->stacktraceBuilder->buildFromException($throwable);
        } else {
            $stacktrace = $this->stacktraceBuilder->buildFromBacktrace(
                debug_backtrace($this->captureStacktraceVariables ? 0 : DEBUG_BACKTRACE_IGNORE_ARGS),
                __FILE__,
                __LINE__ - 3
            );
        }

        $frames = [];
        foreach ($stacktrace->getFrames() as $frame) {
            $classPathAndFilename = $this->renderCleanPathAndFilename($frame->getFile());
            $frames [] = new Frame(
                str_replace('_Original::', '::', (string)$frame->getFunctionName()),
                $classPathAndFilename,
                $frame->getLine(),
                $frame->getRawFunctionName(),
                $frame->getAbsoluteFilePath(),
                $this->captureStacktraceVariables ? $frame->getVars() : [],
                !str_contains($classPathAndFilename, 'Packages/Framework/')
            );
        }
        return new Stacktrace($frames);
    }

    private function addThrowableToEvent(Throwable $throwable, Event $event): void
    {
        if ($throwable instanceof \ErrorException && null === $event->getLevel()) {
            $event->setLevel(Severity::fromError($throwable->getSeverity()));
        }

        $exceptions = [];
        do {
            $exceptions[] = new ExceptionDataBag(
                $throwable,
                $this->prepareStacktrace($throwable),
                new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, true)
            );
        } while ($throwable = $throwable->getPrevious());

        $event->setExceptions($exceptions);
    }
}
