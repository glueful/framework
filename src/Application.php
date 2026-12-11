<?php

declare(strict_types=1);

namespace Glueful;

use Psr\Container\ContainerInterface;
use Glueful\Routing\Router;
use Glueful\Http\BaselineSecurityHeaders;
use Glueful\Http\ContentSecurityPolicy;
use Glueful\Http\Cors;
use Glueful\Http\ServerRequestFactory;
use Glueful\Http\Exceptions\Contracts\ExceptionHandlerInterface;
use Glueful\Events\EventService;
use Glueful\Events\Http\RequestEvent;
use Glueful\Events\Http\ResponseEvent;
use Glueful\Support\SensitiveParamRedactor;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Container\RebindableContainer;

/**
 * Application class - handles HTTP requests
 * All bootstrap logic has been consolidated into Framework class
 */
class Application
{
    private ApplicationContext $context;
    private ContainerInterface $container;
    private LoggerInterface $logger;

    public function __construct(ApplicationContext $context)
    {
        $this->context = $context;
        $this->container = $context->getContainer();
        $this->logger = $this->container->get(LoggerInterface::class);
    }

    /**
     * Handle HTTP requests
     */
    public function handle(Request $request): HttpResponse
    {
        $startTime = microtime(true);
        $this->bindRequest($request);
        $this->beginRequestLifecycle();
        // Read after the lifecycle's reset: read before it, this was the previous request's id
        // (or one the reset discarded), so the log line disagreed with the response.
        $requestId = $this->getRequestId();
        $this->dispatchHttpEvent(RequestEvent::class, static fn() => new RequestEvent($request));

        try {
            // Dispatch via Next-Gen Router
            $router = $this->container->get(Router::class);
            $response = $router->dispatch($request);
        } catch (Throwable $e) {
            // Handle exceptions through centralized exception handler
            $handler = $this->container->get(ExceptionHandlerInterface::class);
            $response = $handler->handle($e, $request);
        }

        // Cross-origin clients must be able to read EVERY response — including error/exception
        // responses, which bypass the router's preflight CORS handling and would otherwise ship
        // without Access-Control-Allow-Origin (so the browser withholds the body). Apply regular
        // CORS headers to the final response here, the single chokepoint that sees both the
        // dispatch and the exception-handler branches. No-op for same-origin or when already set.
        (new Cors([], $this->context))->applyToResponse($request, $response);

        // Same chokepoint for the operator's CSP_HEADER: sent verbatim on every response that does
        // not already carry a policy (SPA documents and explicit controller headers win).
        ContentSecurityPolicy::fromEnv()->applyToResponse($response);

        // And the baseline safe on every response (nosniff, a referrer policy), where not set.
        (new BaselineSecurityHeaders())->applyToResponse($response);

        // Every response names its request: the same id an error body's `request_id` carries and
        // the log line below records. The framework owns it, so it replaces any a handler set; a
        // client-sent X-Request-Id is not echoed.
        $response->headers->set('X-Request-Id', $requestId);

        $this->dispatchHttpEvent(ResponseEvent::class, static fn() => new ResponseEvent($request, $response));

        $totalTime = round((microtime(true) - $startTime) * 1000, 2);
        $this->logger->info(
            'Request completed',
            [
                'type' => 'request',
                'request_id' => $requestId,
                'method' => $request->getMethod(),
                // Paths can themselves be credentials (signed links, magic links).
                // Redact registered sensitive path segments before they reach a sink.
                'uri' => SensitiveParamRedactor::sanitizePath($request->getPathInfo()),
                'time_ms' => $totalTime,
                'status' => $response->getStatusCode(),
                'timestamp' => date('c')
            ]
        );

        return $response;
    }

    /**
     * Terminate request lifecycle
     */
    public function terminate(Request $request, HttpResponse $response): void
    {
        $this->endRequestLifecycle();

        // Minimal cleanup - background tasks handled by Framework
        $this->logger->debug('Request terminated', [
            'method' => $request->getMethod(),
            'status' => $response->getStatusCode()
        ]);
    }

    /**
     * Get the DI container
     */
    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    public function getContext(): ApplicationContext
    {
        return $this->context;
    }

    /**
     * Get or generate request ID
     */
    private function getRequestId(): string
    {
        if (function_exists('request_id')) {
            return request_id();
        }

        // Fallback request ID generation
        return uniqid('req_', true);
    }

    /**
     * Dispatch an HTTP lifecycle event only when something listens for it, so the request path
     * pays nothing when unused. A missing event service or a failing listener never breaks the
     * request (EventService::dispatch() isolates listener exceptions; resolution is guarded here).
     *
     * @param class-string $eventClass
     * @param callable(): object $makeEvent
     */
    private function dispatchHttpEvent(string $eventClass, callable $makeEvent): void
    {
        try {
            if (!$this->container->has(EventService::class)) {
                return;
            }
            $events = $this->container->get(EventService::class);
            if ($events instanceof EventService && $events->hasListeners($eventClass)) {
                $events->dispatch($makeEvent());
            }
        } catch (Throwable $e) {
            $this->logger->warning('HTTP event dispatch failed', [
                'event' => $eventClass,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Make the request being handled the one services get from the container, as a Symfony and
     * a PSR-7 request. Both are otherwise built once from the globals, so in a long-running
     * worker every later request would see the first one (or, where the server does not fill
     * the globals, an empty one).
     */
    private function bindRequest(Request $request): void
    {
        if (!$this->container instanceof RebindableContainer) {
            return;
        }

        $this->container->load([
            Request::class => new ValueDefinition(Request::class, $request),
            'request' => new ValueDefinition('request', $request),
            // Built only if something asks for it (RequestContext does, at request start).
            ServerRequestInterface::class => new FactoryDefinition(
                ServerRequestInterface::class,
                static fn(): ServerRequestInterface => ServerRequestFactory::fromSymfony($request)
            ),
        ]);
    }

    private function beginRequestLifecycle(): void
    {
        if ($this->container->has(\Glueful\Bootstrap\RequestLifecycle::class)) {
            /** @var \Glueful\Bootstrap\RequestLifecycle $lifecycle */
            $lifecycle = $this->container->get(\Glueful\Bootstrap\RequestLifecycle::class);
            $lifecycle->beginRequest();
        }
    }

    private function endRequestLifecycle(): void
    {
        if ($this->container->has(\Glueful\Bootstrap\RequestLifecycle::class)) {
            /** @var \Glueful\Bootstrap\RequestLifecycle $lifecycle */
            $lifecycle = $this->container->get(\Glueful\Bootstrap\RequestLifecycle::class);
            $lifecycle->endRequest();
        }
    }
}
