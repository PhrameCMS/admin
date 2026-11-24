<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Routing\HttpKernel;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class AssetController
{
    /** @var array<string, array{file: string, contentType: string}> */
    public const array DEFAULT_ALLOWLIST = [
        'admin.css' => [
            'file' => 'admin.css',
            'contentType' => 'text/css; charset=utf-8',
        ],
        'admin.js' => [
            'file' => 'admin.js',
            'contentType' => 'application/javascript; charset=utf-8',
        ],
    ];

    private string $assetsDirectory;

    /** @var array<string, array{file: string, contentType: string}> */
    private array $allowlist;

    /**
     * @param array<string, array{file: string, contentType: string}>|null $allowlist
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        ?string $assetsDirectory = null,
        ?array $allowlist = null,
    ) {
        $this->assetsDirectory = $assetsDirectory ?? dirname(__DIR__, 2) . '/assets';
        $this->allowlist = $allowlist ?? self::DEFAULT_ALLOWLIST;
    }

    public function serve(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $requestedFile = is_array($params) && is_string($params['file'] ?? null)
            ? $params['file']
            : '';

        if ($requestedFile === '' || !array_key_exists($requestedFile, $this->allowlist)) {
            return $this->notFound();
        }

        $entry = $this->allowlist[$requestedFile];
        $baseDirectory = realpath($this->assetsDirectory);

        if ($baseDirectory === false) {
            return $this->notFound();
        }

        $resolvedPath = realpath($baseDirectory . DIRECTORY_SEPARATOR . $entry['file']);

        if (
            $resolvedPath === false
            || !str_starts_with($resolvedPath, $baseDirectory . DIRECTORY_SEPARATOR)
            || !is_file($resolvedPath)
        ) {
            return $this->notFound();
        }

        $contents = file_get_contents($resolvedPath);

        if ($contents === false) {
            return $this->notFound();
        }

        return $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', $entry['contentType'])
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::ASSET_CACHE_CONTROL)
            ->withBody($this->streamFactory->createStream($contents));
    }

    private function notFound(): ResponseInterface
    {
        return $this->responseFactory
            ->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', AdminSecurityHeadersMiddleware::HTML_CACHE_CONTROL)
            ->withBody($this->streamFactory->createStream('Asset not found.'));
    }
}
