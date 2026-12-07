<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\WhiteLabel;
use App\V2\WhiteLabel\BrandContext;
use App\V2\WhiteLabel\BrandResolver;
use App\V2\WhiteLabel\CloudflareCustomHostnames;
use App\V2\WhiteLabel\DomainService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Platform admin: every customer domain, its status and whose account it is. */
class AdminDomainsWebController extends Controller
{
    public function __construct(
        private readonly DomainService $domains,
        private readonly CloudflareCustomHostnames $cloudflare,
        private readonly BrandResolver $resolver,
    ) {}

    public function index(): Response
    {
        $brands = WhiteLabel::query()->whereNotNull('domain')->with('owner:id,name,email')->latest('id')->get();
        $registered = [];
        $error = null;

        if ($this->cloudflare->enabled()) {
            try {
                $registered = $this->cloudflare->list();
            } catch (Throwable $exception) {
                report($exception);
                $error = $exception->getMessage();
            }
        }

        return Inertia::render('admin/Domains', [
            'configured' => $this->domains->available(),
            'error' => $error,
            'domains' => $brands->map(fn (WhiteLabel $brand) => [
                'id' => $brand->id,
                'domain' => $brand->domain,
                'brandName' => $brand->brand_name,
                'account' => $brand->owner ? ['name' => $brand->owner->name, 'email' => $brand->owner->email] : null,
                'status' => $this->status($brand),
                'hostnameStatus' => $brand->cloudflare_status,
                'certificateStatus' => $brand->cloudflare_ssl_status,
                'message' => $brand->domain_message,
                'checkedAt' => $brand->domain_checked_at?->toIso8601String(),
            ])->all(),
            'unlinked' => $this->unlinked($registered)->values()->all(),
        ]);
    }

    public function check(WhiteLabel $whiteLabel): RedirectResponse
    {
        $this->domains->check($whiteLabel);

        return back()->with('success', 'Checked '.$whiteLabel->domain.'.');
    }

    public function destroy(WhiteLabel $whiteLabel): RedirectResponse
    {
        if (app(BrandContext::class)->current()?->id === $whiteLabel->id) {
            return back()->with('error', 'You are using this domain right now. Disconnect it from the main app.');
        }

        $domain = $whiteLabel->domain;
        $this->domains->remove($whiteLabel);

        return back()->with('success', "Disconnected {$domain}.");
    }

    /** Delete a hostname that is registered for the zone but belongs to no account. */
    public function destroyUnlinked(string $hostnameId): RedirectResponse
    {
        try {
            // Looked up again here, so this can never delete a hostname an account is using.
            $unused = $this->unlinked($this->cloudflare->list())->contains('id', $hostnameId);

            if ($unused) {
                $this->cloudflare->delete($hostnameId);
            }
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', $exception->getMessage());
        }

        abort_unless($unused, 404);

        return back()->with('success', 'Hostname deleted.');
    }

    private function status(WhiteLabel $brand): string
    {
        return match (true) {
            ! $this->resolver->ownerMayUse($brand) => 'off',
            $brand->isLive() => 'live',
            $brand->verified_domain !== null => 'securing',
            default => 'waiting',
        };
    }

    /** @param  list<array<string, mixed>>  $registered */
    private function unlinked(array $registered): Collection
    {
        $brands = WhiteLabel::query()->get(['cloudflare_hostname_id', 'verified_domain']);
        $ids = $brands->pluck('cloudflare_hostname_id')->filter();
        $names = $brands->pluck('verified_domain')->filter();

        return collect($registered)->reject(
            fn (array $row) => $ids->contains($row['id']) || $names->contains($row['hostname'])
        );
    }
}
