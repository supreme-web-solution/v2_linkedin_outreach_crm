<?php

namespace App\V2\Voice;

use App\Models\VoicePhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Connects a Zernio phone number to Retell:
 * create SIP trunk (inbound host = Retell) -> attach the number -> import it into Retell
 * using Zernio's termination URI and digest credentials.
 */
class VoiceNumberService
{
    private const NEEDS_ID_CHECK = 'Numbers in that country need an identity check first. Choose the country and verify your identity to get one.';

    /** Asked for once per request. */
    private ?array $records = null;

    public function __construct(
        private readonly ZernioVoiceClient $zernio,
        private readonly VoiceProviderInterface $provider,
    ) {}

    /** Free numbers this customer can pick (this app's, not used by any workspace). @return list<array{e164: string, country: string}> */
    public function freeNumbers(int $organizationId): array
    {
        $this->requireConfigured();
        $taken = VoicePhoneNumber::query()->whereIn('status', ['active', 'connecting'])->pluck('e164')->all();

        return collect($this->appNumbers($organizationId))
            ->reject(fn ($n) => in_array($n['e164'], $taken, true))
            ->map(fn ($n) => ['e164' => $n['e164'], 'country' => $n['country']])
            ->values()->all();
    }

    /**
     * Numbers this workspace asked for that are not ready: waiting for approval or turned down.
     *
     * @return list<array{e164: string, country: string, state: 'waiting'|'action'|'setup'|'declined', reason: ?string, verify_url: ?string}>
     */
    public function pendingNumbers(int $organizationId): array
    {
        $this->requireConfigured();

        return collect($this->records())
            ->filter(fn ($n) => $this->askedForBy($n) === $organizationId
                && in_array($n['status'], ['pending_payment', 'pending_regulatory', 'regulatory_declined', 'provisioning', 'verifying'], true))
            ->map(function ($n) {
                $declined = $n['status'] === 'regulatory_declined';
                // The reviewer's words help fix the paperwork, unless they name our suppliers.
                $reason = $declined && $n['decline_reason'] && ! preg_match('/zernio|telnyx|retell/i', $n['decline_reason'])
                    ? mb_substr($n['decline_reason'], 0, 300) : null;

                return [
                    'e164' => $n['e164'],
                    'country' => $n['country'],
                    'state' => match (true) {
                        $declined => 'declined',
                        // Approved: the carrier is still preparing the number.
                        in_array($n['status'], ['provisioning', 'verifying'], true) => 'setup',
                        $n['status'] === 'pending_payment' || $n['info_needed'] => 'action',
                        default => 'waiting',
                    },
                    'reason' => $reason,
                    'verify_url' => $n['status'] === 'pending_regulatory' ? $n['verify_url'] : null,
                ];
            })
            ->values()->all();
    }

    /**
     * Where this person goes to verify their identity for a number in a regulated country.
     * The number is ordered when they finish there, and appears here once approved.
     */
    public function startIdCheck(int $organizationId, string $country, string $returnUrl): string
    {
        $this->requireConfigured();
        $this->requireBuying();
        if (! in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException('Numbers in that country need no identity check. Search for one instead.');
        }
        // Numbers still being approved count too, so a plan cannot be passed by ordering several at once.
        $waiting = collect($this->pendingNumbers($organizationId))->where('state', '!=', 'declined')->count();
        $this->assertRoom($organizationId, '', $waiting);

        return $this->zernio->idCheckLink($country, 'org'.$organizationId.'-id-'.Str::lower(Str::random(12)), $returnUrl, array_filter([
            'companyName' => (string) config('app.name'),
            // The page can only show a logo it is able to fetch.
            'logoUrl' => str_starts_with($logo = asset('images/brand/app-logo.png'), 'https://') ? $logo : null,
        ]));
    }

    /** Connect a free number; the carrier ID is looked up automatically. */
    public function connectFree(int $organizationId, string $e164, ?string $label = null): VoicePhoneNumber
    {
        $this->requireConfigured();
        $this->assertCanAdd($organizationId, $e164);

        $match = collect($this->appNumbers($organizationId))->firstWhere('e164', $e164);
        if (! $match) {
            throw new NumberSetupException('That number is not available. Pick one from the list.');
        }

        return $this->connect($organizationId, $e164, $match['id'], $label);
    }

    /** @return list<array{e164: string, locality: ?string}> */
    public function search(string $country, ?string $areaCode): array
    {
        $this->requireConfigured();

        return $this->zernio->searchAvailable($country, $areaCode);
    }

    /**
     * Countries that cannot be bought outright. Empty if that cannot be looked up,
     * in which case the carrier still refuses them itself.
     *
     * @return list<string>
     */
    public function idCheckCountries(): array
    {
        return rescue(fn () => $this->zernio->countriesNeedingIdCheck(), []);
    }

    /** Get a brand-new number, then connect it. */
    public function buyAndConnect(int $organizationId, string $e164, string $country, ?string $label = null, bool $another = false): VoicePhoneNumber
    {
        $this->requireConfigured();
        $this->requireBuying();
        if (in_array(strtoupper($country), $this->idCheckCountries(), true)) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }
        $this->assertCanAdd($organizationId, $e164);

        try {
            $bought = $this->zernio->purchase($e164, $country, 'org'.$organizationId.'-'.sha1($e164), $another);
        } catch (ConnectionException $e) {
            // No reply does not mean no sale: carry on if the number is already ours.
            report($e);
            $this->records = null;
            $match = rescue(fn () => collect($this->appNumbers($organizationId))->firstWhere('e164', $e164));
            if (! $match) {
                throw new NumberSetupException('Getting your number is taking longer than usual. Wait a minute, refresh this page and look under "Pick a number" before getting another one.');
            }
            $bought = ['id' => $match['id'], 'e164' => $e164];
        }
        if (isset($bought['kyc_url'])) {
            throw new NumberSetupException(self::NEEDS_ID_CHECK);
        }

        return $this->connect($organizationId, $bought['e164'], $bought['id'], $label);
    }

    /** Every carrier number that belongs to this app, in any state. */
    private function records(): array
    {
        return $this->records ??= $this->zernio->listNumbers(
            VoicePhoneNumber::query()->whereNotNull('zernio_number_id')->pluck('zernio_number_id')->map(fn ($id) => (string) $id)->all(),
        );
    }

    /**
     * Numbers ready to use that this workspace may have. One that another workspace bought
     * or verified their identity for is theirs alone.
     *
     * @return list<array{id: string, e164: string, country: string}>
     */
    private function appNumbers(int $organizationId): array
    {
        return array_values(array_filter($this->records(), fn ($n) => $n['status'] === 'active'
            && $n['e164'] !== ''
            && in_array($this->askedForBy($n), [null, $organizationId], true)));
    }

    /** The workspace named on the order, if it was ordered from this app. */
    private function askedForBy(array $number): ?int
    {
        return preg_match('/^org(\d+)-/', $number['intent'], $m) ? (int) $m[1] : null;
    }

    private function requireBuying(): void
    {
        if (! config('ai_calling.numbers.allow_purchase')) {
            throw new NumberSetupException('Getting new numbers is not enabled. Pick one from the list or contact support.');
        }
    }

    private function assertCanAdd(int $organizationId, string $e164): void
    {
        if (VoicePhoneNumber::query()->where('e164', $e164)->where('organization_id', '!=', $organizationId)->whereIn('status', ['active', 'connecting'])->exists()) {
            throw new NumberSetupException('That number is already in use.');
        }

        $this->assertRoom($organizationId, $e164);
    }

    /** The plan and the balance allow one more number besides $e164 and those still waiting. */
    private function assertRoom(int $organizationId, string $e164, int $waiting = 0): void
    {
        $mine = VoicePhoneNumber::query()->where('organization_id', $organizationId)->where('status', 'active')->where('e164', '!=', $e164)->count();
        $limits = app(AiCallingSettings::class)->forOrganization($organizationId);
        if ($mine + $waiting >= $limits['max_numbers']) {
            throw new NumberSetupException('You have reached the number limit for your plan.');
        }

        $fee = (float) config('ai_calling.numbers.monthly_fee_credits');
        $credits = app(VoiceCredits::class);
        if ($fee > 0 && ! $limits['unlimited'] && $credits->balance($organizationId) < $fee) {
            throw new NumberSetupException('A number costs '.rtrim(rtrim(number_format($fee, 2), '0'), '.').' credits a month. Add credits first, then get your number.');
        }
    }

    private function requireConfigured(): void
    {
        if (! $this->zernio->configured() || ! $this->provider->configured()) {
            throw new RuntimeException('Voice providers are not configured.');
        }
    }

    public function connect(int $organizationId, string $e164, string $zernioNumberId, ?string $label = null, ?string $outboundAgentId = null): VoicePhoneNumber
    {
        if (! $this->zernio->configured() || ! $this->provider->configured()) {
            throw new RuntimeException('Zernio and Retell API keys must both be configured.');
        }

        $number = VoicePhoneNumber::query()->updateOrCreate(
            ['organization_id' => $organizationId, 'e164' => $e164],
            ['label' => $label, 'zernio_number_id' => $zernioNumberId, 'status' => 'connecting', 'last_error' => null],
        );

        $attached = false;
        try {
            $this->zernio->disableCalling($zernioNumberId);
            $trunk = $this->zernio->createRetellTrunk('Socifusion '.$e164);
            $this->zernio->attachNumberToTrunk($zernioNumberId, $trunk['id']);
            $attached = true;
            $this->provider->importNumber($e164, $trunk['termination_uri'], $trunk['username'], $trunk['password'], $outboundAgentId);

            $number->forceFill(['zernio_trunk_id' => $trunk['id'], 'status' => 'active'])->save();
            app(VoiceCredits::class)->chargeNumberFee($number);
        } catch (Throwable $e) {
            // Free the number again so setting it up can simply be retried.
            if ($attached) {
                rescue(fn () => $this->zernio->detachNumberFromTrunk($zernioNumberId));
            }
            $number->forceFill(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e;
        }

        return $number->refresh();
    }
}
