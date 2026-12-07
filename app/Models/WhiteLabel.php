<?php

namespace App\Models;

use App\V2\WhiteLabel\BrandResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhiteLabel extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'hide_powered_by' => 'boolean',
            'domain_verified_at' => 'datetime',
            'domain_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $forget = function (WhiteLabel $brand): void {
            BrandResolver::forget($brand->getOriginal('verified_domain'));
            BrandResolver::forget($brand->verified_domain);
        };

        static::saved($forget);
        static::deleted($forget);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** The public address of this brand, or null until its domain is verified. */
    public function url(string $path = ''): ?string
    {
        if (! $this->verified_domain) {
            return null;
        }

        // Local testing runs on *.localhost over plain HTTP on APP_URL's port.
        if (str_ends_with($this->verified_domain, '.localhost')) {
            $port = parse_url((string) config('app.url'), PHP_URL_PORT);
            $base = 'http://'.$this->verified_domain.($port ? ':'.$port : '');
        } else {
            $base = 'https://'.$this->verified_domain;
        }

        return $path === '' ? $base : $base.'/'.ltrim($path, '/');
    }

    public function isLive(): bool
    {
        return $this->verified_domain !== null
            && $this->cloudflare_status === 'active'
            && $this->cloudflare_ssl_status === 'active';
    }

    /** Browser tab icon: their icon, else their logo, else the brand's first letter on its colour. */
    public function tabIconUrl(): string
    {
        return $this->assetUrl('favicon') ?? $this->assetUrl('logo') ?? $this->letterIcon();
    }

    private function letterIcon(): string
    {
        $letter = e(mb_strtoupper(mb_substr(trim((string) $this->brand_name), 0, 1)));
        $color = e($this->primary_color ?: '#2563eb');

        return 'data:image/svg+xml,'.rawurlencode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" rx="14" fill="'.$color.'"/>'
            .'<text x="32" y="33" font-family="Arial,sans-serif" font-size="38" font-weight="700" fill="#fff" text-anchor="middle" dominant-baseline="central">'.$letter.'</text>'
            .'</svg>'
        );
    }

    public function assetUrl(string $kind): ?string
    {
        $path = $kind === 'logo' ? $this->logo_path : $this->favicon_path;

        // Relative, so it is served by whichever host the page is on.
        return $path ? "/brand-assets/{$this->id}/{$kind}?v=".substr(md5($path), 0, 8) : null;
    }
}
