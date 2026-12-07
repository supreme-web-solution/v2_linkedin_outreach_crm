<?php

namespace App\V2\WhiteLabel;

use App\Models\User;
use App\Models\WhiteLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\URL;

/** The brand the app is currently speaking as. Null means the platform's own brand. */
class BrandContext
{
    private const CONTEXT_KEY = 'white_label_id';

    private const CONFIG_KEYS = ['app.name', 'app.url', 'session.domain', 'passkeys.relying_party_id', 'passkeys.allowed_origins'];

    private ?WhiteLabel $current = null;

    /** @var array<string, mixed> Config as it was before any brand was applied. */
    private array $defaults = [];

    public function __construct(private readonly BrandResolver $resolver) {}

    public function current(): ?WhiteLabel
    {
        return $this->current;
    }

    public function platformName(): string
    {
        return (string) ($this->current ? $this->defaults['app.name'] : config('app.name'));
    }

    /** Provider callbacks stay on the platform's own domain, whatever host the person is on. */
    public function callbackBaseUrl(?Request $request = null): string
    {
        if ($this->current) {
            return rtrim((string) $this->defaults['app.url'], '/');
        }

        return rtrim($request?->getSchemeAndHttpHost() ?? (string) config('app.url'), '/');
    }

    /** Apply a brand to a web request or queued job. */
    public function apply(WhiteLabel $brand): void
    {
        if ($this->current === null) {
            foreach (self::CONFIG_KEYS as $key) {
                $this->defaults[$key] = config($key);
            }
        }

        $this->current = $brand;

        config([
            'app.name' => $brand->brand_name,
            // The session cookie must belong to the customer's host, not the platform's.
            'session.domain' => null,
            'passkeys.relying_party_id' => $brand->verified_domain,
            'passkeys.allowed_origins' => [$brand->url()],
        ]);

        // Jobs queued from here carry the brand with them.
        Context::addHidden(self::CONTEXT_KEY, $brand->id);
    }

    public function clear(): void
    {
        if ($this->current === null) {
            return;
        }

        $this->current = null;
        config($this->defaults);
        Context::forgetHidden(self::CONTEXT_KEY);
        URL::forceRootUrl(null);
        URL::forceScheme(null);
    }

    /** Restore the brand a queued job was dispatched under. */
    public function restoreFromContext(): void
    {
        $id = Context::getHidden(self::CONTEXT_KEY);
        $brand = $id ? WhiteLabel::query()->whereNotNull('verified_domain')->find($id) : null;

        if (! $brand) {
            $this->clear();

            return;
        }

        $this->apply($brand);
        URL::forceRootUrl($brand->url());
    }

    /**
     * Send something (an email, a link) as the brand the person belongs to, wherever we are running.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runFor(?User $user, callable $callback): mixed
    {
        $brand = $user ? $this->resolver->forUser($user) : null;

        if (! $brand) {
            return $callback();
        }

        $previous = $this->current;
        $previousUrl = config('app.url');
        $previousRoot = rtrim(URL::to('/'), '/');

        $this->apply($brand);
        config(['app.url' => $brand->url()]);
        URL::forceRootUrl($brand->url());
        URL::forceScheme(parse_url((string) $brand->url(), PHP_URL_SCHEME));

        try {
            return $callback();
        } finally {
            if ($previous) {
                config(['app.url' => $previousUrl]);
                $this->apply($previous);
            } else {
                $this->clear();
            }

            URL::forceRootUrl($previousRoot);
            URL::forceScheme(parse_url($previousRoot, PHP_URL_SCHEME));
        }
    }

    /** A link to the app that stays on the person's own domain. */
    public function urlFor(?User $user, string $path): string
    {
        $brand = $user ? $this->resolver->forUser($user) : null;

        return $brand?->url($path) ?? url($path);
    }
}
