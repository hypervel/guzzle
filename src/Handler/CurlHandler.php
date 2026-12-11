<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\NonSerializableTrait;
use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\DiagnosticValue;
use GuzzleHttp\TransportSharing;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Swoole\Coroutine\CanceledException;

/**
 * HTTP handler that uses cURL easy handles as a transport layer.
 *
 * When using the CurlHandler, custom curl options can be specified as an
 * associative array of curl option constants mapping to values in the
 * **curl** key of the "client" key of the request.
 */
final class CurlHandler
{
    use NonSerializableTrait;

    private const KNOWN_CONSTRUCTOR_OPTIONS = [
        'handle_factory' => true,
        'max_idle_handles' => true,
        'transport_sharing' => true,
    ];

    private CurlFactoryInterface $factory;

    private bool $ownsFactory;

    private bool $closed = false;

    private ?CurlShareHandleState $shareHandleState;

    /**
     * Accepts an associative array of options:
     *
     * - handle_factory: Optional curl factory used to create cURL handles.
     * - max_idle_handles: Optional maximum number of idle cURL easy handles.
     *   Zero disables retention; null or omission keeps the default of 256.
     * - transport_sharing: Optional transport sharing mode.
     *
     * @param array{handle_factory?: ?CurlFactoryInterface, max_idle_handles?: mixed, transport_sharing?: mixed} $options Array of options to use with the handler
     */
    public function __construct(array $options = [])
    {
        foreach ($options as $name => $_) {
            if (!isset(self::KNOWN_CONSTRUCTOR_OPTIONS[$name])) {
                throw new InvalidArgumentException(\sprintf('Invalid CurlHandler constructor option "%s".', DiagnosticValue::escape((string) $name)));
            }
        }

        CurlShareHandleState::assertNoRequiredSharingCustomFactoryConflict($options, 'CurlHandler');
        $transportSharing = $options['transport_sharing'] ?? null;
        $sharingMode = CurlShareHandleState::normalizeMode($transportSharing, 'transport_sharing');

        $maxIdleHandles = $options['max_idle_handles'] ?? 256;
        if (!\is_int($maxIdleHandles) || $maxIdleHandles < 0) {
            throw new InvalidArgumentException('max_idle_handles must be a non-negative integer.');
        }

        if (\array_key_exists('handle_factory', $options) && $options['handle_factory'] !== null) {
            if (isset($options['max_idle_handles'])) {
                throw new InvalidArgumentException('The "max_idle_handles" CurlHandler option cannot be combined with a custom "handle_factory". Configure idle handle retention on the factory instead.');
            }

            $this->shareHandleState = null;
            $this->factory = $options['handle_factory'];
            $this->ownsFactory = false;

            return;
        }

        $this->shareHandleState = $sharingMode !== TransportSharing::NONE
            ? CurlShareHandleState::fromOption($transportSharing)
            : null;

        $this->factory = $this->shareHandleState !== null
            ? new CurlFactory($maxIdleHandles, $this->shareHandleState->mode, $this->shareHandleState)
            : new CurlFactory($maxIdleHandles);

        $this->ownsFactory = true;
    }

    /**
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    public function __invoke(
        #[\SensitiveParameter]
        RequestInterface $request,
        #[\SensitiveParameter]
        array $options
    ): PromiseInterface {
        $this->assertOpen();
        HostValidator::assertRequestHost($request);

        if (isset($options['delay'])) {
            Clock::sleep((int) ($options['delay'] * 1000));
        }

        // A Multiplexing::NONE request option holds unconditionally here:
        // the transfer runs alone during the blocking curl_exec(), and even
        // under persistent transport sharing an in-use connection cannot be
        // joined from another multi handle, so it never shares its
        // connection with a concurrent transfer.
        $easy = $this->factory->create($request, $options);

        try {
            \curl_exec($easy->handle);
        } catch (CanceledException $cancellation) {
            // Swoole throws from the wait when the coroutine is canceled with
            // an exception, and a raw cURL callback can throw one too, leaving
            // Guzzle unaware of how the transfer ended. Rethrowing it keeps
            // promise-based middleware in the handler stack, such as retries,
            // from handling it.
            $easy->interrupted = true;
            CurlFactory::finishCanceled($easy, $this->factory, $cancellation);

            throw $cancellation;
        } catch (\Throwable $e) {
            // Thrown inside curl_exec(), such as by a raw cURL callback, which
            // nothing wraps.
            $easy->interrupted = true;

            try {
                $this->factory->release($easy);
            } catch (\Throwable $releaseFailure) {
                // Preserve the original failure.
            }

            throw $e;
        }

        $easy->errno = \curl_errno($easy->handle);

        // Swoole reports a canceled wait and a callback abort as the same error
        // 42. Only the built-in factory records its callbacks' aborts, so a
        // custom factory's error 42 stays an ordinary transfer failure.
        // Throwing cancellation reaches the catch above with any factory.
        if (CurlFactory::wasCanceled($easy)
            && $this->factory instanceof CurlFactory
            && \Swoole\Coroutine::getCid() > 0
            && (\Swoole\Runtime::getHookFlags() & \SWOOLE_HOOK_NATIVE_CURL) !== 0
        ) {
            $cancellation = new CanceledException('The cURL transfer was canceled.');
            CurlFactory::finishCanceled($easy, $this->factory, $cancellation);

            /** @var PromiseInterface<ResponseInterface, mixed> */
            return P\Create::rejectionFor($cancellation);
        }

        return CurlFactory::finish($this, $easy, $this->factory);
    }

    /**
     * Closes native cURL resources owned by this handler.
     *
     * After closing, the handler is terminal and must not be reused.
     */
    public function close(): void
    {
        $this->doClose(true);
    }

    public function __destruct()
    {
        try {
            $this->doClose(false);
        } catch (\Throwable $e) {
            // Destructors must not throw.
        }
    }

    public function __unserialize(array $data): void
    {
        $this->closed = true;

        throw new \LogicException(static::class.' should never be unserialized');
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            // Programmer misuse (reusing a closed handler), not a transfer failure;
            // intentionally a LogicException outside the GuzzleException hierarchy.
            throw new \BadMethodCallException('Cannot use the cURL handler after it has been closed.');
        }
    }

    private function doClose(bool $explicit): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        try {
            if ($this->ownsFactory && $this->factory instanceof CurlFactory) {
                $this->factory->close();
            }
        } catch (\Throwable $e) {
            if ($explicit) {
                throw $e;
            }
        } finally {
            $this->shareHandleState = null;
        }
    }
}
