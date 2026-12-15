<?php
declare(strict_types=1);

namespace Flownative\Sentry\Tests\Unit;

/*
 * This file is part of the Flownative.Sentry package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Closure;
use Flownative\Sentry\Context\UserContext;
use Flownative\Sentry\Context\UserContextServiceInterface;
use Flownative\Sentry\Exception\InvalidConfigurationException;
use Flownative\Sentry\SentryClient;
use Generator;
use Neos\Flow\Core\ApplicationContext;
use Neos\Flow\Core\Bootstrap;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Session\Session;
use Neos\Flow\Session\SessionManagerInterface;
use Neos\Flow\Utility\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Sentry\ErrorHandler;
use Sentry\Event;
use Sentry\Frame;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Severity;
use Sentry\State\Scope;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;

/**
 * Runs the real SDK with a transport standing in for the Sentry server, so the
 * settings are checked on what would be transmitted, for the capture methods of
 * this package as well as for direct SDK captures.
 */
final class SentryClientDataMinimizationTest extends TestCase
{
    private const FOREIGN_USER = [
        'id' => 'foreign-42',
        'username' => 'foreign-user',
        'email' => 'foreign@example.com',
        'ip_address' => '203.0.113.9',
        'name' => 'Foreign Name',
    ];

    private const SECRET_ARGUMENT = 'secret-argument-value';

    /**
     * @var list<Event>
     */
    private array $sentEvents = [];

    private ?ObjectManagerInterface $previousObjectManager;

    /**
     * The SDK registers these once per process, which PHPUnit would flag inside a test.
     */
    public static function setUpBeforeClass(): void
    {
        ErrorHandler::registerOnceErrorHandler();
        ErrorHandler::registerOnceExceptionHandler();
    }

    protected function setUp(): void
    {
        foreach (['FLOW_PATH_ROOT' => '/flow/root/', 'FLOW_VERSION_BRANCH' => 'test'] as $constant => $value) {
            if (!defined($constant)) {
                define($constant, $value);
            }
        }
        $environment = $this->createMock(Environment::class);
        $environment->method('getContext')->willReturn(new ApplicationContext('Testing'));
        $securityContext = $this->createMock(SecurityContext::class);
        $securityContext->method('isInitialized')->willReturn(true);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnMap([
            [Environment::class, $environment],
            [SecurityContext::class, $securityContext],
        ]);
        $this->previousObjectManager = Bootstrap::$staticObjectManager;
        Bootstrap::$staticObjectManager = $objectManager;
    }

    protected function tearDown(): void
    {
        Bootstrap::$staticObjectManager = $this->previousObjectManager;
        SentrySdk::init();
    }

    public function testDefaultsKeepSessionTagProcessInfoAndUser(): void
    {
        $this->initializeClient()->captureThrowable(new RuntimeException('Boom'));

        $payload = $this->transmittedPayload($this->sentEvents[0]);
        self::assertSame(sha1('session-id'), $payload['tags']['flow_session_sha1']);
        self::assertArrayHasKey('PHP Process PID', $payload['extra']);
        self::assertSame(['flow-7', 'flow-editor', 'flow-editor@example.com'], [$payload['user']['id'], $payload['user']['username'], $payload['user']['email']]);
    }

    public function testSessionTagAndProcessInfoCanBeLeftOut(): void
    {
        $this->initializeClient(['attachSessionTag' => false, 'attachProcessInfo' => false])->captureThrowable(new RuntimeException('Boom'));

        $payload = $this->transmittedPayload($this->sentEvents[0]);
        self::assertArrayNotHasKey('flow_session_sha1', $payload['tags']);
        self::assertSame([], array_filter(array_keys($payload['extra'] ?? []), static fn (string $key): bool => str_starts_with($key, 'PHP Process')));
    }

    public function testUnknownUserContextModeKeepsTheClientFromBeingCreated(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new SentryClient(['dsn' => '', 'environment' => '', 'release' => '', 'userContext' => 'email']);
    }

    public static function restrictiveUserContextCaptures(): Generator
    {
        $capturePaths = [
            'package throwable' => ['package', static fn (SentryClient $client) => $client->captureThrowable(new RuntimeException('Boom'))],
            'package message' => ['package', static fn (SentryClient $client) => $client->captureMessage('Boom', Severity::error())],
            'SDK exception' => ['sdk', static fn () => SentrySdk::getCurrentHub()->captureException(new RuntimeException('Boom'))],
            'SDK message' => ['sdk', static fn () => SentrySdk::getCurrentHub()->captureMessage('Boom')],
            'SDK transaction' => ['sdk', static fn () => SentrySdk::getCurrentHub()->startTransaction(new TransactionContext('GET /newsletter'))->finish()],
        ];
        // Events of this package carry the Flow account, direct SDK captures the user of the scope
        $expectedUsernames = [
            'username' => ['package' => 'flow-editor', 'sdk' => 'foreign-user'],
            'sha1' => ['package' => sha1('flow-editor'), 'sdk' => sha1('foreign-user')],
            'none' => ['package' => null, 'sdk' => null],
        ];
        foreach ($expectedUsernames as $mode => $usernameByOrigin) {
            foreach ($capturePaths as $pathName => [$origin, $capture]) {
                yield $mode . ' via ' . $pathName => [$mode, $capture, $usernameByOrigin[$origin]];
            }
        }
    }

    #[DataProvider('restrictiveUserContextCaptures')]
    public function testRestrictiveUserContextReplacesTheUserOfTheSentEvent(string $mode, Closure $capture, ?string $expectedUsername): void
    {
        $client = $this->initializeClient(['userContext' => $mode]);
        self::setScopeUser(self::FOREIGN_USER);

        $capture($client);

        self::assertCount(1, $this->sentEvents);
        $transmittedUser = $this->transmittedPayload($this->sentEvents[0])['user'] ?? null;
        if ($expectedUsername === null) {
            self::assertNull($transmittedUser);
        } else {
            self::assertSame(['username' => $expectedUsername], array_filter($transmittedUser ?? [], static fn ($value) => $value !== null));
        }
        self::assertSame(self::FOREIGN_USER['email'], $this->currentScopeUser()?->getEmail());
    }

    #[DataProvider('usernameBasedUserContextModes')]
    public function testUsernameBasedUserContextSendsNoUserWithoutUsername(string $mode): void
    {
        $client = $this->initializeClient(['userContext' => $mode], new UserContext());
        self::setScopeUser(array_diff_key(self::FOREIGN_USER, ['username' => true]));

        $client->captureThrowable(new RuntimeException('Boom'));
        SentrySdk::getCurrentHub()->captureMessage('Boom');

        self::assertCount(2, $this->sentEvents);
        foreach ($this->sentEvents as $sentEvent) {
            self::assertArrayNotHasKey('user', $this->transmittedPayload($sentEvent));
        }
    }

    public static function usernameBasedUserContextModes(): array
    {
        return ['username' => ['username'], 'sha1' => ['sha1']];
    }

    public function testServiceUserContextKeepsItsPreviousBehavior(): void
    {
        $client = $this->initializeClient(['userContext' => 'service']);
        self::setScopeUser(self::FOREIGN_USER);

        $client->captureThrowable(new RuntimeException('Boom'));
        SentrySdk::getCurrentHub()->captureMessage('Boom');

        self::assertCount(2, $this->sentEvents);
        $packageUser = $this->transmittedPayload($this->sentEvents[0])['user'];
        self::assertSame(['flow-7', 'flow-editor', 'flow-editor@example.com'], [$packageUser['id'], $packageUser['username'], $packageUser['email']]);
        self::assertSame(self::FOREIGN_USER['email'], $this->transmittedPayload($this->sentEvents[1])['user']['email']);
    }

    public static function stacktraceCapturePaths(): array
    {
        return [
            'package throwable' => [static fn (SentryClient $client) => $client->captureThrowable(self::exceptionThrownWithArgument(self::SECRET_ARGUMENT))],
            'package message' => [static fn (SentryClient $client) => self::callWithArgument(static fn () => $client->captureMessage('Boom', Severity::error()), self::SECRET_ARGUMENT)],
            'SDK exception' => [static fn () => SentrySdk::getCurrentHub()->captureException(self::exceptionThrownWithArgument(self::SECRET_ARGUMENT))],
            'SDK message' => [static fn () => self::callWithArgument(static fn () => SentrySdk::getCurrentHub()->captureMessage('Boom'), self::SECRET_ARGUMENT)],
        ];
    }

    #[DataProvider('stacktraceCapturePaths')]
    public function testStacktraceVariablesAreSentByDefault(Closure $capture): void
    {
        $client = $this->initializeClient();

        $capture($client);

        self::assertCount(1, $this->sentEvents);
        self::assertStringContainsString(self::SECRET_ARGUMENT, json_encode(self::transmittedFrameVars($this->transmittedPayload($this->sentEvents[0])), JSON_THROW_ON_ERROR));
    }

    #[DataProvider('stacktraceCapturePaths')]
    public function testDisabledStacktraceVariablesAreRemovedFromTheSentEvent(Closure $capture): void
    {
        $client = $this->initializeClient(['captureStacktraceVariables' => false]);

        $capture($client);

        self::assertCount(1, $this->sentEvents);
        self::assertSame([], self::transmittedFrameVars($this->transmittedPayload($this->sentEvents[0])));
    }

    public function testRemovingStacktraceVariablesKeepsTheRemainingFrameData(): void
    {
        $this->initializeClient(['captureStacktraceVariables' => false]);

        SentrySdk::getCurrentHub()->captureException(self::exceptionThrownWithArgument(self::SECRET_ARGUMENT));

        self::assertCount(1, $this->sentEvents);
        $frame = self::findFrame($this->sentEvents[0], '::throwWithArgument');
        self::assertSame([], $frame->getVars());
        self::assertSame(__FILE__, $frame->getAbsoluteFilePath());
        self::assertGreaterThan(0, $frame->getLine());
        self::assertNotNull($frame->getContextLine());
    }

    private function initializeClient(array $settings = [], ?UserContext $userContext = null): SentryClient
    {
        $transport = new class ($this->sentEvents) implements TransportInterface {
            public function __construct(private array &$sentEvents)
            {
            }

            public function send(Event $event): Result
            {
                $this->sentEvents[] = $event;
                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        $client = new SentryClient($settings + [
            'dsn' => 'http://key@127.0.0.1/1',
            'environment' => 'testing',
            'release' => 'test',
            'tracesSampleRate' => 1.0,
            'sdkOptions' => ['transport' => $transport],
        ]);

        if ($userContext === null) {
            $userContext = new UserContext();
            $userContext->setId('flow-7');
            $userContext->setUsername('flow-editor');
            $userContext->setEmail('flow-editor@example.com');
        }
        $userContextService = $this->createMock(UserContextServiceInterface::class);
        $userContextService->method('getUserContext')->willReturn($userContext);
        (new ReflectionProperty(SentryClient::class, 'userContextService'))->setValue($client, $userContextService);

        $session = $this->createMock(Session::class);
        $session->method('isStarted')->willReturn(true);
        $session->method('getId')->willReturn('session-id');
        $sessionManager = $this->createMock(SessionManagerInterface::class);
        $sessionManager->method('getCurrentSession')->willReturn($session);
        (new ReflectionProperty(SentryClient::class, 'sessionManager'))->setValue($client, $sessionManager);

        $client->initializeObject();
        return $client;
    }

    /**
     * The event item of the envelope the HTTP transport would send.
     */
    private function transmittedPayload(Event $event): array
    {
        $envelope = (new PayloadSerializer(SentrySdk::getCurrentHub()->getClient()->getOptions()))->serialize($event);
        return json_decode(explode("\n", $envelope)[2], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function transmittedFrameVars(array $payload): array
    {
        $frames = $payload['stacktrace']['frames'] ?? [];
        foreach ($payload['exception']['values'] ?? [] as $exception) {
            array_push($frames, ...($exception['stacktrace']['frames'] ?? []));
        }
        return array_column($frames, 'vars');
    }

    private static function setScopeUser(array $user): void
    {
        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope) use ($user): void {
            $scope->setUser($user);
        });
    }

    private function currentScopeUser(): ?UserDataBag
    {
        $user = null;
        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope) use (&$user): void {
            $user = $scope->getUser();
        });
        return $user;
    }

    private static function findFrame(Event $event, string $functionNameSuffix): Frame
    {
        $stacktraces = [$event->getStacktrace()];
        foreach ($event->getExceptions() as $exceptionDataBag) {
            $stacktraces[] = $exceptionDataBag->getStacktrace();
        }
        foreach ($stacktraces as $stacktrace) {
            foreach ($stacktrace?->getFrames() ?? [] as $frame) {
                if (str_ends_with((string)$frame->getFunctionName(), $functionNameSuffix)) {
                    return $frame;
                }
            }
        }
        self::fail(sprintf('No frame of a function ending with "%s" found', $functionNameSuffix));
    }

    private static function exceptionThrownWithArgument(string $argument): RuntimeException
    {
        // Production php.ini files strip arguments from exception traces
        $previousSetting = ini_set('zend.exception_ignore_args', '0');
        try {
            self::throwWithArgument($argument);
        } catch (RuntimeException $exception) {
            return $exception;
        } finally {
            ini_set('zend.exception_ignore_args', (string)$previousSetting);
        }
    }

    private static function throwWithArgument(string $argument): never
    {
        throw new RuntimeException('Boom');
    }

    private static function callWithArgument(Closure $callback, string $argument): void
    {
        $callback();
    }
}
