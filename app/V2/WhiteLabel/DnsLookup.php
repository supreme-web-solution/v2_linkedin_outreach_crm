<?php

namespace App\V2\WhiteLabel;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Reads public DNS records over HTTPS (avoids stale server caches), falling back to the system resolver. */
class DnsLookup
{
    /** @return list<string> */
    public function txt(string $host): array
    {
        try {
            $response = Http::connectTimeout(3)->timeout(5)->accept('application/dns-json')
                ->get('https://cloudflare-dns.com/dns-query', ['name' => $host, 'type' => 'TXT']);

            if ($response->successful()) {
                return array_values(array_map(
                    // Long records arrive as several quoted chunks.
                    fn (array $answer) => str_replace(['" "', '"'], '', (string) ($answer['data'] ?? '')),
                    (array) $response->json('Answer', []),
                ));
            }
        } catch (Throwable) {
            // Fall through to the system resolver.
        }

        $records = @dns_get_record($host, DNS_TXT) ?: [];

        return array_values(array_map(fn (array $record) => (string) ($record['txt'] ?? ''), $records));
    }
}
