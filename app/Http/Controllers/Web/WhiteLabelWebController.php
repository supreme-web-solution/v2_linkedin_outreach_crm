<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\WhiteLabel;
use App\V2\WhiteLabel\BrandContext;
use App\V2\WhiteLabel\DomainName;
use App\V2\WhiteLabel\DomainService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** An account's own brand and domain. Everything acts on the signed-in account's record only. */
class WhiteLabelWebController extends Controller
{
    public function __construct(private readonly DomainService $domains) {}

    public function edit(Request $request, BrandContext $context): Response
    {
        $brand = $this->find($request);

        return Inertia::render('reseller/WhiteLabel', [
            'platformName' => $context->platformName(),
            'settings' => [
                'brand_name' => $brand?->brand_name ?? '',
                'primary_color' => $brand?->primary_color ?? '',
                'appearance' => $brand?->appearance ?? 'system',
                'support_email' => $brand?->support_email ?? '',
                'hide_powered_by' => (bool) $brand?->hide_powered_by,
                'login_heading' => $brand?->login_heading ?? '',
                'login_text' => $brand?->login_text ?? '',
                'logo_url' => $brand?->assetUrl('logo'),
                'favicon_url' => $brand?->assetUrl('favicon'),
            ],
            'domainsAvailable' => $this->domains->available(),
            'domain' => $brand?->domain ? [
                'name' => $brand->domain,
                'status' => $brand->isLive() ? 'live' : ($brand->verified_domain ? 'securing' : 'waiting'),
                'message' => $brand->domain_message,
                'url' => $brand->url(),
                'records' => $this->domains->records($brand),
            ] : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'brand_name' => ['required', 'string', 'max:60', 'regex:/^[^<>\r\n"]+$/u'],
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/', $this->readableWithWhiteText(...)],
            'appearance' => ['required', Rule::in(['system', 'light', 'dark'])],
            'support_email' => ['nullable', 'email', 'max:191'],
            'hide_powered_by' => ['boolean'],
            'login_heading' => ['nullable', 'string', 'max:80'],
            'login_text' => ['nullable', 'string', 'max:200'],
            // Raster images only: an SVG can carry script.
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
            'favicon' => ['nullable', 'file', 'mimes:png,ico', 'max:256'],
            'remove_logo' => ['boolean'],
            'remove_favicon' => ['boolean'],
        ], [
            'brand_name.regex' => 'The brand name cannot contain quotes or angle brackets.',
            'primary_color.regex' => 'Enter a colour like #2563eb.',
        ]);

        $brand = $this->find($request) ?? new WhiteLabel(['owner_user_id' => $request->user()->id]);

        $brand->fill([
            'brand_name' => trim($data['brand_name']),
            'primary_color' => isset($data['primary_color']) ? strtolower($data['primary_color']) : null,
            'appearance' => $data['appearance'],
            'support_email' => $data['support_email'] ?? null,
            'hide_powered_by' => $request->boolean('hide_powered_by'),
            'login_heading' => $data['login_heading'] ?? null,
            'login_text' => $data['login_text'] ?? null,
        ])->save();

        foreach (['logo', 'favicon'] as $kind) {
            $file = $request->file($kind);

            if ($file instanceof UploadedFile || $request->boolean("remove_{$kind}")) {
                if ($brand->{"{$kind}_path"}) {
                    Storage::disk('local')->delete($brand->{"{$kind}_path"});
                }

                $brand->{"{$kind}_path"} = $file?->store("white-label/{$brand->id}", 'local');
            }
        }

        $brand->save();

        return back()->with('success', 'Brand saved.');
    }

    public function storeDomain(Request $request): RedirectResponse
    {
        abort_unless($this->domains->available(), 404);

        $brand = $this->find($request);

        if (! $brand) {
            return back()->withErrors(['domain' => 'Save your brand name first.']);
        }

        $request->merge(['domain' => DomainName::normalize($request->input('domain'))]);
        $data = $request->validate([
            'domain' => ['required', 'string', new DomainName, Rule::unique('white_labels', 'verified_domain')->ignore($brand->id)],
        ], ['domain.unique' => 'This domain is already connected to another account.']);

        $this->domains->set($brand, $data['domain']);

        return back()->with('success', 'Domain added. Create the records below, then check the connection.');
    }

    public function checkDomain(Request $request): RedirectResponse
    {
        abort_unless($this->domains->available(), 404);

        $brand = $this->find($request) ?? abort(404);
        $this->domains->check($brand);

        return $brand->isLive()
            ? back()->with('success', 'Your domain is live.')
            : back();
    }

    public function destroyDomain(Request $request): RedirectResponse
    {
        $brand = $this->find($request) ?? abort(404);
        $this->domains->remove($brand);

        return back()->with('success', 'Domain removed.');
    }

    /** Logos are public: they appear on the sign-in page. */
    public function asset(WhiteLabel $whiteLabel, string $kind): StreamedResponse
    {
        $path = $kind === 'logo' ? $whiteLabel->logo_path : $whiteLabel->favicon_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function find(Request $request): ?WhiteLabel
    {
        return WhiteLabel::query()->where('owner_user_id', $request->user()->id)->first();
    }

    /** Buttons put white text on this colour, so it needs a 3:1 contrast with white. */
    private function readableWithWhiteText(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
            return;
        }

        $channels = array_map(function (string $hex): float {
            $channel = hexdec($hex) / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($value, 1), 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        if (1.05 / ($luminance + 0.05) < 3) {
            $fail('Choose a darker colour so white button text stays readable.');
        }
    }
}
