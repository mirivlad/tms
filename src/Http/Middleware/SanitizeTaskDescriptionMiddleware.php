<?php

declare(strict_types=1);

namespace Tms\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tms\Application\TaskDescriptionConverter;
use Tms\Security\TaskDescriptionSanitizer;

final class SanitizeTaskDescriptionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly TaskDescriptionSanitizer $sanitizer)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = $request->getParsedBody();
        $format = is_array($body) ? ($body['description_format'] ?? TaskDescriptionConverter::FORMAT_HTML) : TaskDescriptionConverter::FORMAT_HTML;
        if (is_array($body)
            && $format === TaskDescriptionConverter::FORMAT_HTML
            && is_string($body['description'] ?? null)) {
            $body['description'] = $this->sanitizer->sanitize((string) $body['description']);
            $request = $request->withParsedBody($body);
        }

        return $handler->handle($request);
    }
}
