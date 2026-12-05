<?php

declare(strict_types=1);

namespace Glueful\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * PSR-7 Server Request Factory
 *
 * Creates PSR-7 compliant ServerRequest objects from globals.
 * Uses Nyholm PSR-7 implementation.
 */
class ServerRequestFactory
{
    /**
     * Create ServerRequest from globals
     *
     * Creates a PSR-7 ServerRequest object using global variables:
     * - $_SERVER
     * - $_FILES
     * - $_COOKIE
     * - $_GET
     * - $_POST
     *
     * @return ServerRequestInterface
     */
    public static function fromGlobals(): ServerRequestInterface
    {
        $psr17Factory = new Psr17Factory();

        $creator = new ServerRequestCreator(
            $psr17Factory, // ServerRequestFactory
            $psr17Factory, // UriFactory
            $psr17Factory, // UploadedFileFactory
            $psr17Factory  // StreamFactory
        );

        $request = $creator->fromGlobals();

        $content = file_get_contents('php://input');

        return self::withJsonBody($request, (string) ($_SERVER['CONTENT_TYPE'] ?? ''), $content);
    }

    /**
     * Create a PSR-7 request from a Symfony request, for a server (such as a long-running
     * worker) that hands the application a request without filling the PHP globals.
     */
    public static function fromSymfony(Request $symfonyRequest): ServerRequestInterface
    {
        $psr17Factory = new Psr17Factory();
        $request = (new PsrHttpFactory($psr17Factory, $psr17Factory, $psr17Factory, $psr17Factory))
            ->createRequest($symfonyRequest);

        return self::withJsonBody(
            $request,
            (string) $symfonyRequest->headers->get('Content-Type', ''),
            $symfonyRequest->getContent()
        );
    }

    /**
     * Parse a JSON body into the request's parsed body, as PHP does for form posts.
     */
    private static function withJsonBody(
        ServerRequestInterface $request,
        string $contentType,
        string|false $content
    ): ServerRequestInterface {
        if (!str_contains($contentType, 'application/json') || $content === '' || $content === false) {
            return $request;
        }

        $parsedBody = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($parsedBody)) {
            $request = $request->withParsedBody($parsedBody);
        }

        return $request;
    }
}
