<?php

namespace App\V2\Voice;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Zernio Voice API: phone numbers and carrier connectivity.
 * Retell runs the AI; Zernio numbers reach Retell through a SIP trunk
 * (create trunk -> attach number -> import number into Retell).
 */
class ZernioVoiceClient
{
    public function configured(): bool
    {
        return filled(config('ai_calling.zernio.api_key'));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) config('ai_calling.zernio.base_url'))
            ->withToken((string) config('ai_calling.zernio.api_key'))
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }

    /**
     * Create a trunk whose inbound host is Retell. Returns the digest credentials
     * (shown only once by Zernio) that Retell needs to dial out through Zernio.
     *
     * @return array{id: string, termination_uri: string, username: string, password: string}
     */
    public function createRetellTrunk(string $label): array
    {
        $res = $this->check($this->http()->post('/v1/phone-numbers/sip-trunks', [
            'label' => $label,
            'sipHost' => (string) config('ai_calling.zernio.retell_sip_host'),
            'sipPort' => (int) config('ai_calling.zernio.retell_sip_port'),
            'transport' => (string) config('ai_calling.zernio.retell_sip_transport'),
        ]), 'create trunk');

        return [
            'id' => (string) ($res['id'] ?? ''),
            'termination_uri' => (string) data_get($res, 'termination.uri', 'sip.telnyx.com'),
            'username' => (string) data_get($res, 'termination.username', ''),
            'password' => (string) ($res['digestPassword'] ?? ''),
        ];
    }

    public function attachNumberToTrunk(string $numberId, string $trunkId): void
    {
        $this->check($this->http()->post("/v1/phone-numbers/{$numberId}/sip-trunk", ['trunkId' => $trunkId]), 'attach number');
    }

    public function detachNumberFromTrunk(string $numberId): void
    {
        $this->checkGone($this->http()->delete("/v1/phone-numbers/{$numberId}/sip-trunk"), 'detach number');
    }

    public function deleteTrunk(string $trunkId): void
    {
        $this->checkGone($this->http()->delete("/v1/phone-numbers/sip-trunks/{$trunkId}"), 'delete trunk');
    }

    /** Gives the number back for good, which ends its monthly charge. It must be off any trunk. */
    public function releaseNumber(string $numberId): void
    {
        $response = $this->http()->delete("/v1/phone-numbers/{$numberId}");

        if ($response->status() === 400 && str_contains(strtolower($response->body()), 'releas')) {
            return; // Already released, or being released.
        }
        $this->checkGone($response, 'release number');
    }

    /** The carrier refuses to attach a number that still has its own calling switched on. */
    public function disableCalling(string $numberId): void
    {
        $response = $this->http()->delete("/v1/phone-numbers/{$numberId}/voice");

        // 409 also covers "already on a trunk"; attaching then reports the real state.
        if ($response->status() !== 409) {
            $this->check($response, 'turn off number calling');
        }
    }

    /**
     * Price in cents per minute for this destination, and whether the carrier would
     * refuse the call. The price is null when it cannot be fetched (billing then uses
     * the default). Refusals are not cached, so an unblocked country works at once.
     *
     * @return array{cents: ?float, blocked: bool}
     */
    public function quote(string $from, string $to): array
    {
        $unknown = ['cents' => null, 'blocked' => false];
        if (! $this->configured()) {
            return $unknown;
        }

        $key = 'ai_calling.rate.'.md5($from.'>'.$to);
        if (($cached = Cache::get($key)) !== null) {
            return ['cents' => (float) $cached, 'blocked' => false];
        }

        try {
            $res = $this->check($this->http()->timeout(10)->get('/v1/voice/calls/estimate', [
                'from' => $from, 'to' => $to, 'minutes' => 1, 'via' => 'trunk',
            ]), 'estimate call');
        } catch (Throwable $e) {
            Log::channel('ai_calling')->warning('Could not fetch the call rate, using the default', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return $unknown;
        }

        $usd = $res['perMinuteUsd'] ?? null;
        $cents = is_numeric($usd) && (float) $usd > 0 ? round((float) $usd * 100, 4) : null;
        $blocked = data_get($res, 'trunk.wouldBlock') === true;

        if ($cents !== null && ! $blocked) {
            Cache::put($key, $cents, now()->addHours(12));
        }

        return ['cents' => $cents, 'blocked' => $blocked];
    }

    /**
     * This app's numbers, whatever state they are in. The carrier account is shared
     * with other products, so a number counts only when it is filed under this app's
     * profile, or when this app already has it on record.
     *
     * @param  list<string>  $recordedIds  carrier IDs this app has on record
     * @return list<array{id: string, e164: string, country: string, status: string, intent: string, decline_reason: ?string, info_needed: bool, verify_url: ?string}>
     */
    public function listNumbers(array $recordedIds = []): array
    {
        $profileId = $this->findProfileId();
        if ($profileId === null && $recordedIds === []) {
            return [];
        }

        $res = $this->check($this->http()->get('/v1/phone-numbers'), 'list numbers');
        $out = [];
        foreach ((array) ($res['numbers'] ?? []) as $n) {
            // The owner comes back as { _id, name }, or as a bare ID.
            $owner = data_get($n, 'profileId._id') ?? data_get($n, 'profileId');
            $ours = ($profileId !== null && $owner === $profileId) || in_array((string) ($n['_id'] ?? ''), $recordedIds, true);

            if ($ours && filled($n['_id'] ?? null)) {
                $verify = (string) (($n['verifyUrl'] ?? null) ?: ($n['onfidoVerificationUrl'] ?? ''));
                $out[] = [
                    'id' => (string) $n['_id'],
                    'e164' => (string) ($n['phoneNumber'] ?? ''),
                    'country' => (string) ($n['country'] ?? ''),
                    'status' => (string) ($n['status'] ?? ''),
                    'intent' => (string) ($n['purchaseIntentId'] ?? ''),
                    'decline_reason' => ($n['regulatoryDeclineReason'] ?? null) ?: null,
                    'info_needed' => ($n['regulatoryInfoStatus'] ?? '') === 'action_required',
                    'verify_url' => str_starts_with($verify, 'https://') ? $verify : null,
                ];
            }
        }

        return $out;
    }

    /**
     * A one-time page, hosted by the carrier, where someone proves who they are to get
     * a number in a regulated country. Nothing is bought until they send it in.
     *
     * @param  array<string, string>  $branding  whose request the page says it is
     */
    public function idCheckLink(string $country, string $intentId, string $returnUrl, array $branding): string
    {
        $res = $this->check($this->http()->post('/v1/phone-numbers/kyc/share', [
            'profileId' => $this->ensureProfileId(),
            'country' => strtoupper($country),
            'purchaseIntentId' => $intentId,
            'language' => 'en',
            'branding' => $branding,
            'redirect_url' => $returnUrl,
        ]), 'create identity check link');

        $url = (string) ($res['url'] ?? '');
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Zernio identity check link came back without a web address');
        }

        return $url;
    }

    /** @return list<array{e164: string, locality: ?string}> */
    public function searchAvailable(string $country, ?string $areaCode = null, int $limit = 10): array
    {
        $res = $this->check($this->http()->get('/v1/phone-numbers/available', array_filter([
            'country' => strtoupper($country), 'areaCode' => $areaCode, 'limit' => $limit,
        ], fn ($v) => $v !== null && $v !== '')), 'search numbers');

        return collect((array) ($res['numbers'] ?? []))
            ->filter(fn ($n) => filled($n['phoneNumber'] ?? null))
            ->map(fn ($n) => ['e164' => (string) $n['phoneNumber'], 'locality' => $n['locality'] ?? null])
            ->values()->all();
    }

    /** This app's own profile: the configured one, otherwise found by name. Null until it exists. */
    private function findProfileId(): ?string
    {
        if (filled($configured = config('ai_calling.zernio.profile_id'))) {
            return (string) $configured;
        }

        $name = $this->profileName();
        $res = $this->check($this->http()->get('/v1/profiles', ['name' => $name, 'includeOverLimit' => 'true']), 'list profiles');
        // Match the name here too, so another product's profile can never be picked.
        $match = collect((array) ($res['profiles'] ?? []))->first(fn ($p) => ($p['name'] ?? null) === $name);

        return filled($match['_id'] ?? null) ? (string) $match['_id'] : null;
    }

    /** The profile new numbers are filed under, created the first time it is needed. */
    private function ensureProfileId(): string
    {
        if ($found = $this->findProfileId()) {
            return $found;
        }

        $response = $this->http()->post('/v1/profiles', [
            'name' => $this->profileName(), 'description' => 'Phone numbers for this app only.',
        ]);

        // Created by another request in the meantime.
        if ($response->status() === 409 && filled($existing = $response->json('details.existingProfileId'))) {
            return (string) $existing;
        }

        $id = (string) data_get($this->check($response, 'create profile'), 'profile._id', '');
        if ($id === '') {
            throw new RuntimeException('Zernio create profile returned no id');
        }

        return $id;
    }

    private function profileName(): string
    {
        return (string) config('ai_calling.zernio.profile_name');
    }

    /**
     * Countries where a number is only sold after an identity check.
     *
     * @return list<string> two-letter codes
     */
    public function countriesNeedingIdCheck(): array
    {
        return Cache::remember('ai_calling.id_check_countries', now()->addDay(), function () {
            $res = $this->check($this->http()->timeout(10)->get('/v1/phone-numbers/countries'), 'list countries');

            return collect((array) ($res['countries'] ?? $res))
                ->filter(fn ($c) => data_get($c, 'needsKyc') === true)
                ->map(fn ($c) => strtoupper((string) data_get($c, 'code')))
                ->values()->all();
        });
    }

    /**
     * Buys one exact number (billed monthly to the platform account).
     *
     * @param  bool  $another  someone confirmed they want it although a number was bought minutes ago
     * @return array{id: string, e164: string}|array{kyc_url: string}
     */
    public function purchase(string $e164, string $country, string $intentId, bool $another = false): array
    {
        $response = $this->http()->post('/v1/phone-numbers/purchase', [
            'profileId' => $this->ensureProfileId(),
            'phoneNumber' => $e164, 'country' => strtoupper($country), 'connectWhatsapp' => false, 'purchaseIntentId' => $intentId,
        ] + ($another ? ['allowMultiple' => true] : []));

        // The carrier counts purchases on the whole account, so this can follow someone else's.
        if ($response->status() === 409 && $response->json('code') === 'PURCHASE_VELOCITY') {
            throw new RecentPurchaseException('A number was bought a few minutes ago. Confirm that you want this one too.');
        }
        $res = $this->check($response, 'buy number');

        if (($res['status'] ?? '') === 'kyc_required') {
            return ['kyc_url' => (string) ($res['kycUrl'] ?? '')];
        }

        // Nothing was bought: the account owner has to finish payment setup first.
        if (filled($res['checkoutUrl'] ?? null)) {
            throw new RuntimeException('Zernio needs payment setup before it will sell a number. Finish it here: '.$res['checkoutUrl']);
        }

        $id = (string) (data_get($res, 'phoneNumber.id') ?? $res['numberId'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Zernio buy number returned no id');
        }

        return ['id' => $id, 'e164' => (string) (data_get($res, 'phoneNumber.phoneNumber') ?? $res['phoneNumber'] ?? $e164)];
    }

    /** @return array<mixed> */
    public function estimate(string $to, string $from, int $minutes = 1): array
    {
        return $this->check($this->http()->get('/v1/voice/calls/estimate', [
            'to' => $to, 'from' => $from, 'minutes' => $minutes, 'via' => 'trunk',
        ]), 'estimate');
    }

    /** For removing something: finding it gone already is as good. */
    private function checkGone(Response $response, string $what): void
    {
        if ($response->status() !== 404) {
            $this->check($response, $what);
        }
    }

    /** @return array<mixed> */
    private function check(Response $response, string $what): array
    {
        if ($response->failed()) {
            throw new RuntimeException("Zernio {$what} failed ({$response->status()}): ".mb_substr((string) $response->body(), 0, 300));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
