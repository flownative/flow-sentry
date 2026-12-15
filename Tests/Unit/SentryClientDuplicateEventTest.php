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

use Flownative\Sentry\Exception\InvalidConfigurationException;
use Flownative\Sentry\SentryClient;
use LogicException;
use Neos\Flow\Core\ApplicationContext;
use Neos\Flow\Core\Bootstrap;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Utility\Environment;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\ErrorHandler;
use Sentry\Event;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Runs the real SDK with a transport standing in for the Sentry server.
 */
final class SentryClientDuplicateEventTest extends TestCase
{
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
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnMap([
            [Environment::class, $environment],
            [SecurityContext::class, $this->createMock(SecurityContext::class)],
        ]);
        $this->previousObjectManager = Bootstrap::$staticObjectManager;
        Bootstrap::$staticObjectManager = $objectManager;
    }

    protected function tearDown(): void
    {
        Bootstrap::$staticObjectManager = $this->previousObjectManager;
        SentrySdk::init();
    }

    public function testThrowablesAreNotDeduplicatedByDefault(): void
    {
        $client = $this->initializeClient();
        $throwable = new RuntimeException('Logged and thrown on');

        $client->captureThrowable($throwable);
        SentrySdk::getCurrentHub()->captureException($throwable);

        self::assertCount(2, $this->sentEvents);
    }

    public function testSameSkipsAThrowableCapturedItselfOrAsPrevious(): void
    {
        $client = $this->initializeClient(['capture' => ['deduplicateThrowables' => 'same']]);
        $original = new RuntimeException('Driver failure');
        $wrapper = new LogicException('Query failed', 0, $original);

        $client->captureThrowable($original);
        $skippedResult = $client->captureThrowable($original);
        SentrySdk::getCurrentHub()->captureException($original);
        $client->captureThrowable($wrapper);
        $client->captureThrowable($wrapper);

        self::assertCount(2, $this->sentEvents);
        self::assertSame(LogicException::class, $this->sentEvents[1]->getExceptions()[0]->getType());
        self::assertTrue($skippedResult->suceess);
        self::assertSame('', $skippedResult->eventId);
    }

    public function testSameSkipsThePreviousOfACapturedWrapper(): void
    {
        $client = $this->initializeClient(['capture' => ['deduplicateThrowables' => 'same']]);
        $original = new RuntimeException('Driver failure');

        $client->captureThrowable(new LogicException('Query failed', 0, new RuntimeException('Statement failed', 0, $original)));
        $client->captureThrowable($original);

        self::assertCount(1, $this->sentEvents);
    }

    public function testPreviousAlsoSkipsAWrapperOfACapturedThrowable(): void
    {
        $client = $this->initializeClient(['capture' => ['deduplicateThrowables' => 'previous']]);
        $original = new RuntimeException('Driver failure');

        $client->captureThrowable($original);
        SentrySdk::getCurrentHub()->captureException(new LogicException('Query failed', 0, $original));
        $client->captureThrowable(new RuntimeException('Another incident'));

        self::assertCount(2, $this->sentEvents);
        self::assertSame('Another incident', $this->sentEvents[1]->getExceptions()[0]->getValue());
    }

    public function testExcludedThrowableIsNotRemembered(): void
    {
        $client = $this->initializeClient(['capture' => [
            'deduplicateThrowables' => 'previous',
            'excludeExceptionCodes' => [1797328901],
        ]]);
        $excluded = new RuntimeException('Excluded', 1797328901);

        SentrySdk::getCurrentHub()->captureException($excluded);
        $client->captureThrowable(new LogicException('Wrapper', 0, $excluded));

        self::assertCount(1, $this->sentEvents);
    }

    public function testUnknownDeduplicationModeKeepsTheClientFromBeingCreated(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new SentryClient(['dsn' => '', 'environment' => '', 'release' => '', 'capture' => ['deduplicateThrowables' => 'chain']]);
    }

    public function testSdkListenersAreRegisteredByDefault(): void
    {
        $this->initializeClient();

        self::assertNotNull(SentrySdk::getCurrentHub()->getIntegration(ExceptionListenerIntegration::class));
        self::assertNotNull(SentrySdk::getCurrentHub()->getIntegration(ErrorListenerIntegration::class));
    }

    public function testSdkListenersCanBeLeftOut(): void
    {
        $this->initializeClient(['captureUncaughtExceptions' => false, 'capturePhpErrors' => false]);

        self::assertNull(SentrySdk::getCurrentHub()->getIntegration(ExceptionListenerIntegration::class));
        self::assertNull(SentrySdk::getCurrentHub()->getIntegration(ErrorListenerIntegration::class));
        self::assertNotNull(SentrySdk::getCurrentHub()->getIntegration(FatalErrorListenerIntegration::class));
    }

    private function initializeClient(array $settings = []): SentryClient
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
            'sdkOptions' => ['transport' => $transport],
        ]);
        $client->initializeObject();
        return $client;
    }
}
