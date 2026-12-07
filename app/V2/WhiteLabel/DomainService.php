<?php

namespace App\V2\WhiteLabel;

use App\Models\WhiteLabel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The life of a customer domain: named, proven (ownership record), registered for HTTPS, removed.
 * Nothing is sent to Cloudflare until ownership is proven.
 */
class DomainService
{
    private const EMPTY = [
        'domain' => null,
        'verified_domain' => null,
        'verification_token' => null,
        'domain_verified_at' => null,
        'domain_checked_at' => null,
        'domain_message' => null,
        'cloudflare_hostname_id' => null,
        'cloudflare_status' => null,
        'cloudflare_ssl_status' => null,
        'cloudflare_txt_name' => null,
        'cloudflare_txt_value' => null,
    ];

    public function __construct(
        private readonly CloudflareCustomHostnames $cloudflare,
        private readonly DnsLookup $dns,
    ) {}

    /** Custom domains can only be offered once the platform side is set up. */
    public function available(): bool
    {
        return $this->cloudflare->enabled() && filled(config('whitelabel.cname_target'));
    }

    public function set(WhiteLabel $brand, string $domain): void
    {
        if ($brand->domain === $domain) {
            return;
        }

        $this->release($brand);

        $brand->forceFill([...self::EMPTY, 'domain' => $domain, 'verification_token' => Str::random(40)])->save();
    }

    public function remove(WhiteLabel $brand): void
    {
        $this->release($brand);
        $brand->forceFill(self::EMPTY)->save();
    }

    /** Remove the hostname from Cloudflare. A failure is logged: the app stops serving it either way. */
    public function release(WhiteLabel $brand): void
    {
        // Only a proven domain was ever registered, so an unproven claim can never delete another's hostname.
        if (! $brand->verified_domain || ! $this->cloudflare->enabled()) {
            return;
        }

        try {
            $id = $brand->cloudflare_hostname_id
                ?: ($this->cloudflare->findByHostname($brand->verified_domain)['id'] ?? null);

            if ($id) {
                $this->cloudflare->delete($id);
            }
        } catch (Throwable $exception) {
            Log::warning('Custom domain could not be removed from Cloudflare.', [
                'domain' => $brand->verified_domain,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function check(WhiteLabel $brand): void
    {
        if (! $brand->domain) {
            return;
        }

        $brand->domain_checked_at = now();

        if (! $brand->verified_domain && ! $this->verify($brand)) {
            return;
        }

        $this->sync($brand);
    }

    private function verify(WhiteLabel $brand): bool
    {
        // Always the ownership record: a CNAME pointing here proves nothing about which account added it.
        if (! in_array($brand->verification_token, $this->dns->txt($this->recordName($brand->domain)), true)) {
            $brand->forceFill(['domain_message' => 'We cannot see the TXT record yet. New records can take a few minutes to a few hours to appear.'])->save();

            return false;
        }

        try {
            $brand->forceFill([
                'verified_domain' => $brand->domain,
                'domain_verified_at' => now(),
                'domain_message' => null,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            $brand->forceFill([
                'verified_domain' => null,
                'domain_verified_at' => null,
                'domain_message' => 'This domain is already connected to another account. Contact support if it is yours.',
            ])->save();

            return false;
        }

        return true;
    }

    /** Register the hostname, or refresh how far its certificate has got. */
    public function sync(WhiteLabel $brand): void
    {
        if (! $brand->verified_domain || ! $this->cloudflare->enabled()) {
            $brand->save();

            return;
        }

        try {
            $state = $brand->cloudflare_hostname_id ? $this->cloudflare->get($brand->cloudflare_hostname_id) : null;
            $state ??= $this->cloudflare->create($brand->verified_domain);

            $live = $state['status'] === 'active' && $state['ssl_status'] === 'active';

            $brand->forceFill([
                'cloudflare_hostname_id' => $state['id'],
                'cloudflare_status' => $state['status'],
                'cloudflare_ssl_status' => $state['ssl_status'],
                'cloudflare_txt_name' => $state['txt_name'],
                'cloudflare_txt_value' => $state['txt_value'],
                'domain_message' => $live ? null : 'Your domain is confirmed. The secure certificate is still being set up: keep the CNAME record in place.',
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('Custom domain setup failed.', [
                'domain' => $brand->verified_domain,
                'error' => $exception->getMessage(),
            ]);

            $brand->forceFill(['domain_message' => 'We could not finish setting up the secure certificate. Please try again in a few minutes.'])->save();
        }
    }

    public function recordName(string $domain): string
    {
        return '_app-verify.'.$domain;
    }

    /** @return list<array{type: string, name: string, value: string}> */
    public function records(WhiteLabel $brand): array
    {
        if (! $brand->domain) {
            return [];
        }

        $records = [
            ['type' => 'TXT', 'name' => $this->recordName($brand->domain), 'value' => (string) $brand->verification_token],
            ['type' => 'CNAME', 'name' => $brand->domain, 'value' => (string) config('whitelabel.cname_target')],
        ];

        if (! $brand->isLive() && $brand->cloudflare_txt_name && $brand->cloudflare_txt_value) {
            $records[] = ['type' => 'TXT', 'name' => $brand->cloudflare_txt_name, 'value' => $brand->cloudflare_txt_value];
        }

        return $records;
    }
}
