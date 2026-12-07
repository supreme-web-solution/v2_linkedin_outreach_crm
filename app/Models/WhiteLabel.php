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

    public function assetUrl(string $kind): ?string
    {
        $path = $kind === 'logo' ? $this->logo_path : $this->favicon_path;

        // Relative, so it is served by whichever host the page is on.
        return $path ? "/brand-assets/{$this->id}/{$kind}?v=".substr(md5($path), 0, 8) : null;
    }
}
