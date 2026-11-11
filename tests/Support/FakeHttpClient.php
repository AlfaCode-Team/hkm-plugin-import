<?php

declare(strict_types=1);

namespace Tests\Plugins\Import\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientResponse;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\PendingRequestContract;

final class FakeHttpClient implements HttpClientPort
{
    /** @var list<array{method:string,url:string,options:array<string,mixed>}> */
    public array $requests = [];

    /** @param \Closure(string,string,array<string,mixed>): HttpClientResponse $handler */
    public function __construct(private readonly \Closure $handler) {}

    public function request(string $method, string $url, array $options = []): HttpClientResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return ($this->handler)($method, $url, $options);
    }

    public function get(string $url, array $query = []): HttpClientResponse
    {
        return $this->request('GET', $url, ['query' => $query]);
    }

    public function post(string $url, array $data = []): HttpClientResponse
    {
        return $this->request('POST', $url, ['json' => $data]);
    }

    public function put(string $url, array $data = []): HttpClientResponse
    {
        return $this->request('PUT', $url, ['json' => $data]);
    }

    public function patch(string $url, array $data = []): HttpClientResponse
    {
        return $this->request('PATCH', $url, ['json' => $data]);
    }

    public function delete(string $url, array $data = []): HttpClientResponse
    {
        return $this->request('DELETE', $url, ['json' => $data]);
    }

    public function pending(): PendingRequestContract
    {
        throw new \LogicException('not needed');
    }

    public static function json(array $body, int $status = 200): HttpClientResponse
    {
        return new HttpClientResponse($status, (string) json_encode($body));
    }
}
