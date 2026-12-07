<?php

namespace App\V2\WhiteLabel;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cloudflare for SaaS custom hostnames: Cloudflare issues the certificate for a customer's
 * hostname and forwards its traffic to the zone's fallback origin.
 */
class CloudflareCustomHostnames
{
    public function enabled(): bool
    {
        return filled(config('whitelabel.cloudflare.api_token'))
            && filled(config('whitelabel.cloudflare.zone_id'));
    }

    /** @return array{id: string, status: ?string, ssl_status: ?string, txt_name: ?string, txt_value: ?string} */
    public function create(string $hostname): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->path(), [
            'hostname' => $hostname,
            'ssl' => ['method' => 'http', 'type' => 'dv', 'settings' => ['min_tls_version' => '1.2']],
        ]));

        // Already registered (for example a retry after a lost response): adopt it.
        if ($response->status() === 409 && ($existing = $this->findByHostname($hostname))) {
            return $existing;
        }

        return $this->normalize($this->result($response));
    }

    /** Null when Cloudflare no longer has it. */
    public function get(string $id): ?array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->path($id)));

        return $response->status() === 404 ? null : $this->normalize($this->result($response));
    }

    public function findByHostname(string $hostname): ?array
    {
        $result = $this->result($this->send(
            fn (PendingRequest $http) => $http->get($this->path(), ['hostname' => $hostname])
        ));

        foreach ($result as $row) {
            if (($row['hostname'] ?? null) === $hostname) {
                return $this->normalize($row);
            }
        }

        return null;
    }

    /** Every custom hostname on the zone, for the admin list. */
    public function list(): array
    {
        $rows = [];

        for ($page = 1; $page <= 20; $page++) {
            $response = $this->send(fn (PendingRequest $http) => $http->get($this->path(), ['page' => $page, 'per_page' => 50]));

            foreach ($this->result($response) as $row) {
                $rows[] = [...$this->normalize($row), 'hostname' => (string) ($row['hostname'] ?? '')];
            }

            if ($page >= (int) $response->json('result_info.total_pages', 1)) {
                break;
            }
        }

        return $rows;
    }

    public function delete(string $id): void
    {
        $response = $this->send(fn (PendingRequest $http) => $http->delete($this->path($id)));

        if ($response->status() !== 404) {
            $this->result($response);
        }
    }

    /** @param  callable(PendingRequest): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request(Http::baseUrl('https://api.cloudflare.com/client/v4')
                ->withToken((string) config('whitelabel.cloudflare.api_token'))
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(20));
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Could not reach Cloudflare.', previous: $exception);
        }
    }

    private function result(Response $response): array
    {
        if (! $response->successful() || $response->json('success') === false) {
            throw new RuntimeException(
                'Cloudflare '.$response->status().': '.($response->json('errors.0.message') ?? 'request failed')
            );
        }

        return (array) $response->json('result');
    }

    private function path(string $id = ''): string
    {
        return '/zones/'.config('whitelabel.cloudflare.zone_id').'/custom_hostnames'.($id === '' ? '' : '/'.rawurlencode($id));
    }

    private function normalize(array $result): array
    {
        if (empty($result['id'])) {
            throw new RuntimeException('Cloudflare returned no hostname.');
        }

        return [
            'id' => (string) $result['id'],
            'status' => $result['status'] ?? null,
            'ssl_status' => $result['ssl']['status'] ?? null,
            'txt_name' => $result['ownership_verification']['name'] ?? null,
            'txt_value' => $result['ownership_verification']['value'] ?? null,
        ];
    }
}
