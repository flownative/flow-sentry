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
use Flownative\Sentry\Scrubbing\EventScrubberInterface;
use Flownative\Sentry\Scrubbing\FrameVarsScrubber;
use Flownative\Sentry\Scrubbing\ValuePatternScrubber;
use Flownative\Sentry\SentryClient;
use LogicException;
use Neos\Flow\Core\ApplicationContext;
use Neos\Flow\Core\Bootstrap;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Utility\Environment;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\CheckInStatus;
use Sentry\ErrorHandler;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Severity;
use Sentry\State\Scope;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Stringable;

class ScrubberTestPersonalData implements Stringable
{
    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

final class RecordingScrubber implements EventScrubberInterface
{
    /**
     * @var list<array>
     */
    public static array $seenExtra = [];

    public function scrub(Event $event, ?EventHint $hint): ?Event
    {
        self::$seenExtra[] = $event->getExtra();
        return $event;
    }
}

final class DiscardingScrubber implements EventScrubberInterface
{
    public function scrub(Event $event, ?EventHint $hint): ?Event
    {
        return null;
    }
}

final class FailingScrubber implements EventScrubberInterface
{
    public function scrub(Event $event, ?EventHint $hint): ?Event
    {
        throw new LogicException('Scrubber failed for visitor@example.com');
    }
}

/**
 * Runs the real SDK with a transport standing in for the Sentry server, so the
 * scrubbers are checked on what would be transmitted.
 */
final class SentryClientScrubberChainTest extends TestCase
{
    private const EMAIL_SCRUBBER = [
        'patterns' => ['className' => ValuePatternScrubber::class, 'options' => ['patterns' => ['email']]],
    ];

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
        RecordingScrubber::$seenExtra = [];
    }

    protected function tearDown(): void
    {
        Bootstrap::$staticObjectManager = $this->previousObjectManager;
        SentrySdk::init();
    }

    public function testScrubbersApplyToEventsOfThePackageAndOfTheSdk(): void
    {
        // Built at runtime, as the source context of stack frames shows the lines around a capture
        $email = implode('@', ['visitor', 'example.com']);
        // ValuePatternScrubber does not look into the arguments of stack frames
        $client = $this->initializeClient(['scrubbers' => self::EMAIL_SCRUBBER + [
            'frameVars' => ['className' => FrameVarsScrubber::class],
        ]]);
        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope) use ($email): void {
            $scope->setExtra('note', 'Reply to ' . $email);
        });

        $client->captureThrowable(new RuntimeException('No account for ' . $email));
        $client->captureMessage('Mail to ' . $email . ' bounced', Severity::warning());
        SentrySdk::getCurrentHub()->captureMessage('Mail to ' . $email . ' bounced');

        self::assertCount(3, $this->sentEvents);
        foreach ($this->sentEvents as $sentEvent) {
            $payload = json_encode($this->transmittedPayload($sentEvent), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($email, $payload);
            self::assertStringContainsString('[Filtered]', $payload);
        }
    }

    public function testCheckInsPassTheScrubbers(): void
    {
        $this->initializeClient(['scrubbers' => self::EMAIL_SCRUBBER]);

        \Sentry\captureCheckIn('visitor@example.com', CheckInStatus::ok());

        self::assertCount(1, $this->sentEvents);
        self::assertSame('[Filtered]', $this->sentEvents[0]->getCheckIn()?->getMonitorSlug());
    }

    public function testRedactedSpanKeysDoNotSurviveInTheTransactionPayload(): void
    {
        $this->initializeClient(['scrubbers' => self::EMAIL_SCRUBBER, 'tracesSampleRate' => 1.0]);

        $transaction = SentrySdk::getCurrentHub()->startTransaction(new TransactionContext('GET /newsletter'));
        $spanContext = new SpanContext();
        $spanContext->setOp('db.query');
        $spanContext->setDescription('SELECT subscriber');
        $span = $transaction->startChild($spanContext);
        $span->setTags(['visitor@example.com' => 'subscriber', 'db.system' => 'mysql']);
        $span->setData(['visitor@example.com' => ['subscribed' => true], 'db.rows' => 3]);
        $span->setStatus(SpanStatus::ok());
        $span->finish();
        $transaction->finish();

        self::assertCount(1, $this->sentEvents);
        $sentEvent = $this->sentEvents[0];
        self::assertStringNotContainsString('visitor@example.com', json_encode($this->transmittedPayload($sentEvent), JSON_THROW_ON_ERROR));
        self::assertCount(1, $sentEvent->getSpans());
        $sentSpan = $sentEvent->getSpans()[0];
        self::assertSame(['[Filtered]' => 'subscriber', 'db.system' => 'mysql'], $sentSpan->getTags());
        self::assertSame(['[Filtered]' => ['subscribed' => true], 'db.rows' => 3], $sentSpan->getData());
        self::assertSame((string)$span->getSpanId(), (string)$sentSpan->getSpanId());
        self::assertSame((string)$transaction->getTraceId(), (string)$sentSpan->getTraceId());
        self::assertSame((string)$transaction->getSpanId(), (string)$sentSpan->getParentSpanId());
        self::assertSame('db.query', $sentSpan->getOp());
        self::assertSame('SELECT subscriber', $sentSpan->getDescription());
        self::assertSame((string)SpanStatus::ok(), (string)$sentSpan->getStatus());
        self::assertSame($span->getStartTimestamp(), $sentSpan->getStartTimestamp());
        self::assertSame($span->getEndTimestamp(), $sentSpan->getEndTimestamp());
    }

    public function testScrubbersSeeEventsOnlyAfterTheExcludesAndTheRedactionOfTypes(): void
    {
        $client = $this->initializeClient([
            'redaction' => ['types' => [ScrubberTestPersonalData::class => true]],
            'capture' => ['excludeExceptionCodes' => [1765800001]],
            'scrubbers' => ['recording' => ['className' => RecordingScrubber::class]],
        ]);

        $client->captureThrowable(new RuntimeException('Boom', 1765800001));
        SentrySdk::getCurrentHub()->captureException(new RuntimeException('Boom', 1765800001));
        $client->captureThrowable(new RuntimeException('Boom'), ['customer' => new ScrubberTestPersonalData('Jane Doe')]);

        self::assertCount(1, RecordingScrubber::$seenExtra);
        $customer = RecordingScrubber::$seenExtra[0]['customer'];
        self::assertSame(ScrubberTestPersonalData::class, $customer['__class']);
        self::assertArrayHasKey('__shape', $customer);
        self::assertStringNotContainsString('Jane Doe', json_encode($customer, JSON_THROW_ON_ERROR));
    }

    public function testFrameVarsScrubberRemovesTheShapeTheRedactionOfTypesKeeps(): void
    {
        $settings = ['redaction' => ['types' => [ScrubberTestPersonalData::class => true]]];
        $throwable = self::exceptionThrownWithArgument(new ScrubberTestPersonalData('Jane Doe'));

        $this->initializeClient($settings)->captureThrowable($throwable);
        $this->initializeClient($settings + ['scrubbers' => ['frameVars' => ['className' => FrameVarsScrubber::class]]])->captureThrowable($throwable);

        self::assertCount(2, $this->sentEvents);
        self::assertStringContainsString('__shape', json_encode(self::transmittedFrameVars($this->transmittedPayload($this->sentEvents[0])), JSON_THROW_ON_ERROR));
        self::assertSame([], self::transmittedFrameVars($this->transmittedPayload($this->sentEvents[1])));
    }

    public function testThrowableWhoseEventAScrubberDiscardsIsNoFailure(): void
    {
        $result = $this->initializeClient(['scrubbers' => ['discarding' => ['className' => DiscardingScrubber::class]]])
            ->captureThrowable(new RuntimeException('Boom'));

        self::assertSame([], $this->sentEvents);
        self::assertTrue($result->suceess);
        self::assertSame('', $result->eventId);
    }

    public function testFailingScrubberIsReportedByAnEventBuiltFromScratch(): void
    {
        $result = $this->initializeClient(['scrubbers' => ['failing' => ['className' => FailingScrubber::class]]])
            ->captureThrowable(new RuntimeException('No account for visitor@example.com', 1765800002));

        self::assertTrue($result->suceess);
        self::assertCount(1, $this->sentEvents);
        self::assertSame('Flownative Sentry event scrubber failed – the original event was discarded', $this->sentEvents[0]->getMessage());
        $payload = $this->transmittedPayload($this->sentEvents[0]);
        self::assertSame('failing', $payload['extra']['scrubber']);
        self::assertSame(LogicException::class, $payload['extra']['scrubber_exception_class']);
        self::assertSame(RuntimeException::class, $payload['extra']['original_exception_class']);
        self::assertSame(1765800002, $payload['extra']['original_exception_code']);
        self::assertArrayNotHasKey('exception', $payload);
        self::assertStringNotContainsString('visitor@example.com', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function testWrongScrubberEntryKeepsTheClientFromBeingCreated(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        new SentryClient([
            'dsn' => 'http://key@127.0.0.1/1',
            'environment' => 'testing',
            'release' => 'test',
            'scrubbers' => ['broken' => ['className' => 'Acme\NoSuchScrubber']],
        ]);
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
        return array_values(array_filter(array_column($frames, 'vars')));
    }

    private static function exceptionThrownWithArgument(object $argument): RuntimeException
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

    private static function throwWithArgument(object $argument): never
    {
        throw new RuntimeException('Boom');
    }
}
