<?php

namespace App\V2\WhiteLabel;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Cleans up and checks a hostname a customer wants to connect. */
class DomainName implements ValidationRule
{
    private const RESERVED_ENDINGS = ['localhost', 'local', 'internal', 'test', 'invalid', 'example', 'arpa', 'lan', 'home', 'corp', 'onion'];

    /** Endings where the registered name itself has three labels (example.co.uk). */
    private const COMPOUND_SUFFIXES = [
        'co.uk', 'org.uk', 'me.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'co.za', 'com.br', 'com.mx',
        'co.in', 'co.jp', 'com.sg', 'com.ng', 'org.ng', 'co.ke', 'com.pk', 'com.ph', 'com.gh',
    ];

    /** A pasted web address becomes just the hostname. */
    public static function normalize(?string $value): string
    {
        $host = strtolower(trim((string) $value));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host) ?? $host;
        $host = preg_split('#[/?\#]#', $host)[0] ?? '';

        return rtrim($host, '.');
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $host = (string) $value;

        // Letters, digits and hyphens only: this also rejects ports, user@, wildcards and IP addresses.
        if (strlen($host) > 191
            || ! preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{1,59})$/D', $host)) {
            $fail('Enter an address like app.yourbrand.com.');

            return;
        }

        $labels = explode('.', $host);

        if (in_array(end($labels), self::RESERVED_ENDINGS, true)) {
            $fail('Enter a real, public domain name.');

            return;
        }

        foreach ($this->reserved() as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                $fail('That domain cannot be used.');

                return;
            }
        }

        if (count($labels) <= $this->registeredLabels($labels)) {
            $fail('Use a subdomain such as app.'.$host.' rather than the domain on its own.');
        }
    }

    /** @param  list<string>  $labels */
    private function registeredLabels(array $labels): int
    {
        return in_array(implode('.', array_slice($labels, -2)), self::COMPOUND_SUFFIXES, true) ? 3 : 2;
    }

    /** @return list<string> */
    private function reserved(): array
    {
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $labels = explode('.', $appHost);

        return array_values(array_filter(array_unique([
            $appHost,
            // The platform's whole domain: app.example.com also reserves example.com.
            implode('.', array_slice($labels, -$this->registeredLabels($labels))),
            (string) config('whitelabel.cname_target'),
            ...(array) config('whitelabel.app_hosts'),
            ...(array) config('whitelabel.reserved_domains'),
        ]), fn (string $domain) => str_contains($domain, '.')));
    }
}
