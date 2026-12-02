<?php

namespace App\V2\Outreach;

use App\Jobs\FetchAudienceEmailBatchJob;
use App\Jobs\FetchAudiencePhoneBatchJob;
use App\Jobs\FetchSnPhoneBatchJob;
use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\User;
use App\Models\V2LeadContactOverlay;
use App\Models\V2OutreachCampaign;
use App\Models\V2OutreachImportLead;
use App\Models\V2OutreachLead;
use Illuminate\Support\Facades\Log;
use App\V2\Services\EmailEnrichmentLimiter;
use App\V2\Services\UnipileProfileContactService;

class OutreachContactEnrichmentService
{
    public function __construct(
        private readonly OutreachLeadContactResolver $resolver,
        private readonly OutreachLeadReadinessService $readiness,
        private readonly UnipileProfileContactService $contactService,
    ) {}

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @return array<int, array{list_hash: string, list_src: string, record_ids: array<int>}>
     */
    public function phoneFetchBatches(array $leadLists, ?int $userId = null): array
    {
        $preview = $this->readiness->previewForLists($leadLists, [], $userId);

        return $preview['phone_fetch']['batches'] ?? [];
    }

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @return array<int, array{src: string, list_hash: string, record_id: int, phone: string}>
     */
    public function whatsAppVerifyCandidates(array $leadLists, ?int $userId = null, int $limit = 25): array
    {
        $candidates = [];
        $remaining = max(1, $limit);

        foreach ($leadLists as $list) {
            if ($remaining <= 0) {
                break;
            }
            $hash = (string) ($list['list_hash'] ?? '');
            $src = (string) ($list['list_src'] ?? '');
            if ($hash === '' || ! in_array($src, ['aud', 'sn', 'csv'], true)) {
                continue;
            }

            if ($src === 'csv') {
                if (! $userId) {
                    continue;
                }
                $importList = \App\Models\V2OutreachImportList::query()
                    ->where('user_id', $userId)
                    ->where('list_hash', $hash)
                    ->first();
                if (! $importList) {
                    continue;
                }
                $rows = V2OutreachImportLead::query()
                    ->where('import_list_id', $importList->id)
                    ->whereNotNull('phone')->where('phone', '!=', '')
                    ->where(fn ($q) => $q->whereNull('whatsapp_provider_id')->orWhere('whatsapp_provider_id', ''))
                    ->orderBy('id')
                    ->limit($remaining)
                    ->get(['id', 'phone', 'linkedin_id']);
                foreach ($rows as $row) {
                    $candidates[] = [
                        'src' => 'csv',
                        'list_hash' => $hash,
                        'record_id' => (int) $row->id,
                        'phone' => trim((string) $row->phone),
                        'linkedin_key' => $this->resolver->normalizeLinkedinKey($row->linkedin_id),
                    ];
                    $remaining--;
                }
            } elseif ($src === 'aud') {
                $rows = AudienceList::query()
                    ->where('audience_id', $hash)
                    ->whereNotNull('con_phone')->where('con_phone', '!=', '')
                    ->where(fn ($q) => $q->whereNull('whatsapp_provider_id')->orWhere('whatsapp_provider_id', ''))
                    ->orderBy('id')
                    ->limit($remaining)
                    ->get(['id', 'con_phone', 'con_public_identifier', 'con_id']);
                foreach ($rows as $row) {
                    $profileId = trim((string) ($row->con_public_identifier ?: $row->con_id ?: ''));
                    $candidates[] = [
                        'src' => 'aud',
                        'list_hash' => $hash,
                        'record_id' => (int) $row->id,
                        'phone' => trim((string) $row->con_phone),
                        'linkedin_key' => $this->resolver->normalizeLinkedinKey($profileId),
                    ];
                    $remaining--;
                }
            } else {
                $rows = SnLead::query()
                    ->where('sn_list_id', $hash)
                    ->whereNotNull('phone')->where('phone', '!=', '')
                    ->where(fn ($q) => $q->whereNull('whatsapp_provider_id')->orWhere('whatsapp_provider_id', ''))
                    ->orderBy('id')
                    ->limit($remaining)
                    ->get(['id', 'phone', 'lid', 'sn_lid']);
                foreach ($rows as $row) {
                    $candidates[] = [
                        'src' => 'sn',
                        'list_hash' => $hash,
                        'record_id' => (int) $row->id,
                        'phone' => trim((string) $row->phone),
                        'linkedin_key' => $this->resolver->normalizeLinkedinKey($row->lid ?: $row->sn_lid),
                    ];
                    $remaining--;
                }
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @param  array<int, string>|null  $requiredChannels
     * @return array<int, array{channel: string, src: string, list_hash: string, record_id: int, identifier: string, linkedin_key: string}>
     */
    public function handleResolveCandidates(array $leadLists, ?int $userId = null, ?array $requiredChannels = null, int $limit = 25): array
    {
        $candidates = [];
        $remaining = max(1, $limit);
        $channels = $requiredChannels !== null
            ? array_values(array_intersect(OutreachChannelRegistry::enabledSocialHandleChannels(), $requiredChannels))
            : OutreachChannelRegistry::enabledSocialHandleChannels();

        if ($channels === []) {
            return [];
        }

        foreach ($leadLists as $list) {
            if ($remaining <= 0) {
                break;
            }
            $hash = (string) ($list['list_hash'] ?? '');
            $src = (string) ($list['list_src'] ?? '');
            if ($hash === '' || ! in_array($src, ['csv', 'sn'], true)) {
                continue;
            }

            if ($src === 'csv') {
                if (! $userId) {
                    continue;
                }
                $importList = \App\Models\V2OutreachImportList::query()
                    ->where('user_id', $userId)
                    ->where('list_hash', $hash)
                    ->first();
                if (! $importList) {
                    continue;
                }

                $query = V2OutreachImportLead::query()->where('import_list_id', $importList->id)->where(function ($q) use ($channels) {
                    foreach ($channels as $channel) {
                        $h = "{$channel}_handle";
                        $p = "{$channel}_provider_id";
                        $q->orWhere(function ($inner) use ($h, $p) {
                            $inner->whereNotNull($h)->where($h, '!=', '')
                                ->where(fn ($pQ) => $pQ->whereNull($p)->orWhere($p, ''));
                        });
                    }
                })->orderBy('id')->limit($remaining);

                foreach ($query->get() as $row) {
                    foreach ($channels as $channel) {
                        if ($remaining <= 0) {
                            break 2;
                        }
                        $handle = trim((string) ($row->{"{$channel}_handle"} ?? ''));
                        $provider = trim((string) ($row->{"{$channel}_provider_id"} ?? ''));
                        if ($handle === '' || $provider !== '') {
                            continue;
                        }
                        $candidates[] = [
                            'channel' => $channel,
                            'src' => 'csv',
                            'list_hash' => $hash,
                            'record_id' => (int) $row->id,
                            'identifier' => $handle,
                            'linkedin_key' => $this->resolver->normalizeLinkedinKey($row->linkedin_id),
                        ];
                        $remaining--;
                    }
                }
            } else {
                $query = SnLead::query()->where('sn_list_id', $hash)->where(function ($q) use ($channels) {
                    foreach ($channels as $channel) {
                        $h = "{$channel}_handle";
                        $p = "{$channel}_provider_id";
                        $q->orWhere(function ($inner) use ($h, $p) {
                            $inner->whereNotNull($h)->where($h, '!=', '')
                                ->where(fn ($pQ) => $pQ->whereNull($p)->orWhere($p, ''));
                        });
                    }
                })->orderBy('id')->limit($remaining);

                foreach ($query->get() as $row) {
                    foreach ($channels as $channel) {
                        if ($remaining <= 0) {
                            break 2;
                        }
                        $handle = trim((string) ($row->{"{$channel}_handle"} ?? ''));
                        $provider = trim((string) ($row->{"{$channel}_provider_id"} ?? ''));
                        if ($handle === '' || $provider !== '') {
                            continue;
                        }
                        $candidates[] = [
                            'channel' => $channel,
                            'src' => 'sn',
                            'list_hash' => $hash,
                            'record_id' => (int) $row->id,
                            'identifier' => $handle,
                            'linkedin_key' => $this->resolver->normalizeLinkedinKey($row->lid ?: $row->sn_lid),
                        ];
                        $remaining--;
                    }
                }
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @return array{matched: int, skipped: int, updated: int}
     */
    public function importCsv(User $user, string $csvContent, array $leadLists): array
    {
        $allowedKeys = collect($this->resolver->collectLinkedinKeys($leadLists))
            ->map(fn ($k) => $this->resolver->normalizeLinkedinKey($k))
            ->filter()
            ->flip();

        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent)) ?: [];
        if ($lines === []) {
            return ['matched' => 0, 'skipped' => 0, 'updated' => 0];
        }

        $headers = str_getcsv(array_shift($lines) ?: '');
        $headerMap = $this->mapCsvHeaders($headers);

        $matched = 0;
        $skipped = 0;
        $updated = 0;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $cols = str_getcsv($line);
            $row = $this->parseCsvRow($cols, $headerMap);
            $linkedinKey = $this->resolver->normalizeLinkedinKey(
                $row['linkedin_url'] ?? $row['linkedin_id'] ?? $row['linkedin'] ?? ''
            );

            if ($linkedinKey === '' || ! isset($allowedKeys[$linkedinKey])) {
                $skipped++;

                continue;
            }

            $matched++;
            $payload = array_filter([
                'email' => $row['email'] ?? null,
                'phone' => isset($row['phone']) ? app(\App\V2\Integrations\Unipile\UnipileProvider::class)->normalizePhone($row['phone']) : null,
                'instagram_handle' => $this->cleanHandle($row['instagram'] ?? $row['instagram_handle'] ?? null),
                'telegram_handle' => $this->cleanHandle($row['telegram'] ?? $row['telegram_handle'] ?? null),
                'twitter_handle' => $this->cleanHandle($row['twitter'] ?? $row['twitter_handle'] ?? $row['x'] ?? null),
            ], fn ($v) => $v !== null && $v !== '');

            if ($payload === []) {
                continue;
            }

            V2LeadContactOverlay::updateOrCreate(
                ['user_id' => $user->id, 'linkedin_key' => $linkedinKey],
                $payload,
            );

            $this->applyOverlayToSourceRows($user->id, $linkedinKey, $payload);
            $updated++;
        }

        return compact('matched', 'skipped', 'updated');
    }

    public function verifyWhatsAppBatch(User $user, array $candidates, int $limit = 25): array
    {
        $verified = 0;
        $failed = 0;

        foreach (array_slice($candidates, 0, $limit) as $index => $candidate) {
            if ($index > 0) {
                $this->paceMessagingLookup();
            }

            try {
                $result = $this->contactService->verifyWhatsAppForUser($user, $candidate['phone']);
            } catch (\Throwable) {
                $failed++;

                continue;
            }

            if ($result['verified'] && $result['provider_id']) {
                $this->persistWhatsApp($candidate, $result['provider_id'], $user->id, $candidate['linkedin_key'] ?? '');
                $verified++;
            } else {
                $this->markWhatsAppUnreachable($candidate);
                $failed++;
            }
        }

        return ['verified' => $verified, 'failed' => $failed, 'remaining' => max(0, count($candidates) - $limit)];
    }

    public function resolveHandlesBatch(User $user, array $candidates, int $limit = 25): array
    {
        $resolved = 0;
        $failed = 0;
        $skipped = 0;

        foreach (array_slice($candidates, 0, $limit) as $index => $candidate) {
            if ($index > 0) {
                $this->paceMessagingLookup();
            }

            try {
                $providerId = $this->contactService->resolvePlatformIdentifier(
                    $user,
                    $candidate['channel'],
                    $candidate['identifier'],
                );
            } catch (\Throwable) {
                $skipped++;

                continue;
            }

            if ($providerId) {
                $this->persistPlatformId($candidate, $providerId, $user->id);
                $resolved++;
            } else {
                $failed++;
            }
        }

        return [
            'resolved' => $resolved,
            'failed' => $failed,
            'skipped' => $skipped,
            'remaining' => max(0, count($candidates) - $limit),
        ];
    }

    /**
     * Resolve @handles to provider IDs for every lead in a campaign before the first send.
     * Soci-created Instagram/Telegram/X campaigns should not require manual "Resolve handles".
     *
     * @return array{resolved: int, failed: int, skipped: int, remaining: int}
     */
    public function resolveHandlesForCampaign(V2OutreachCampaign $campaign, ?int $limit = null): array
    {
        $user = User::query()->find((int) $campaign->user_id);
        if (! $user) {
            return ['resolved' => 0, 'failed' => 0, 'skipped' => 0, 'remaining' => 0];
        }

        $nodes = is_array($campaign->node_model) ? $campaign->node_model : [];
        $required = OutreachChannelRegistry::requiredChannelsForNodes($nodes);
        $channels = array_values(array_intersect(
            OutreachChannelRegistry::enabledSocialHandleChannels(),
            $required,
        ));

        if ($channels === []) {
            return ['resolved' => 0, 'failed' => 0, 'skipped' => 0, 'remaining' => 0];
        }

        $cap = max(1, min(500, $limit ?? 500));
        $resolved = 0;
        $failed = 0;
        $skipped = 0;
        $lookups = 0;

        $leads = V2OutreachLead::query()
            ->where('outreach_campaign_id', $campaign->id)
            ->orderBy('id')
            ->limit($cap)
            ->get();

        foreach ($leads as $lead) {
            $meta = is_array($lead->meta) ? $lead->meta : [];

            foreach ($channels as $channel) {
                $providerField = "{$channel}_provider_id";
                if (trim((string) ($meta[$providerField] ?? '')) !== '') {
                    continue;
                }

                $handle = $this->socialHandleForLead($lead, $meta, $channel);
                if ($handle === '' && $channel === 'telegram') {
                    $handle = preg_replace('/\D+/', '', (string) ($lead->phone ?? '')) ?? '';
                }
                if ($handle === '') {
                    continue;
                }

                if ($lookups > 0) {
                    $this->paceMessagingLookup();
                }
                $lookups++;

                try {
                    $providerId = $this->contactService->resolvePlatformIdentifier($user, $channel, $handle);
                } catch (\Throwable $e) {
                    $skipped++;
                    Log::info('[Outreach] Handle resolve skipped for campaign lead', [
                        'campaign_id' => $campaign->id,
                        'lead_id' => $lead->id,
                        'channel' => $channel,
                        'error' => $e->getMessage(),
                    ]);

                    if ($e instanceof \App\V2\Integrations\Unipile\UnipileException && $e->isDisconnectedAccount()) {
                        Log::warning('[Outreach] Handle resolve stopped — account disconnected', [
                            'campaign_id' => $campaign->id,
                            'channel' => $channel,
                        ]);

                        return [
                            'resolved' => $resolved,
                            'failed' => $failed,
                            'skipped' => $skipped,
                            'remaining' => max(0, $leads->count() - $resolved - $failed),
                        ];
                    }

                    continue;
                }

                if ($providerId === null || $providerId === '') {
                    $failed++;

                    continue;
                }

                $handleField = "{$channel}_handle";
                if (trim((string) ($meta[$handleField] ?? '')) === '') {
                    $meta[$handleField] = ltrim($handle, '@');
                }
                $meta[$providerField] = $providerId;
                $lead->forceFill(['meta' => $meta])->save();
                $this->persistProviderIdForLeadSource($lead, $channel, $providerId, (int) $user->id);
                $resolved++;
            }
        }

        $remaining = V2OutreachLead::query()
            ->where('outreach_campaign_id', $campaign->id)
            ->where(function ($q) use ($channels) {
                foreach ($channels as $channel) {
                    $q->orWhere(function ($inner) use ($channel) {
                        $inner->where(function ($m) use ($channel) {
                            $m->whereNull('meta->'.$channel.'_provider_id')
                                ->orWhere('meta->'.$channel.'_provider_id', '');
                        })->where(function ($m) use ($channel) {
                            $m->whereNotNull('meta->'.$channel.'_handle')
                                ->where('meta->'.$channel.'_handle', '!=', '');
                        });
                    });
                }
            })
            ->count();

        return [
            'resolved' => $resolved,
            'failed' => $failed,
            'skipped' => $skipped,
            'remaining' => max(0, $remaining),
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function socialHandleForLead(V2OutreachLead $lead, array $meta, string $channel): string
    {
        $handle = ltrim(trim((string) ($meta["{$channel}_handle"] ?? '')), '@');
        if ($handle !== '') {
            return $handle;
        }

        return $this->handleFromProfileUrl((string) ($lead->profile_url ?? ''), $channel);
    }

    public function handleFromProfileUrl(string $profileUrl, string $channel): string
    {
        $profileUrl = trim($profileUrl);
        if ($profileUrl === '') {
            return '';
        }

        $pattern = match ($channel) {
            'instagram' => '~instagram\.com/([^/?#]+)~i',
            'twitter' => '~(?:twitter\.com|x\.com)/([^/?#]+)~i',
            'telegram' => '~t\.me/([^/?#]+)~i',
            default => null,
        };

        if ($pattern === null || ! preg_match($pattern, $profileUrl, $matches)) {
            return '';
        }

        $handle = ltrim(trim((string) ($matches[1] ?? '')), '@');

        return in_array(strtolower($handle), ['p', 'reel', 'stories'], true) ? '' : $handle;
    }

    /**
     * One paced batch: extract from LinkedIn (when applicable), verify WhatsApp phones, resolve social handles.
     *
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @param  array<int, array<string, mixed>>  $nodeModel
     * @return array<string, mixed>
     */
    public function prepareContactsBatch(User $user, array $leadLists, array $nodeModel, ?int $batchSize = null): array
    {
        $batchSize = max(1, min(50, $batchSize ?? app(\App\V2\Services\EmailEnrichmentLimiter::class)->batchSize()));
        $preview = $this->readiness->previewForLists($leadLists, $nodeModel, $user->id);
        $required = $this->readiness->requiredChannels($nodeModel);

        $emailsQueued = in_array('email', $required, true)
            ? $this->queueEmailBatch($user, $leadLists, $nodeModel, $batchSize)
            : 0;
        $phonesQueued = (in_array('email', $required, true) || in_array('whatsapp', $required, true))
            ? $this->queuePhoneBatch($leadLists, $user->id, $batchSize)
            : 0;

        $whatsapp = ['verified' => 0, 'failed' => 0, 'remaining' => 0];
        if ($preview['whatsapp_verify']['can_verify'] ?? false) {
            $waCandidates = $this->whatsAppVerifyCandidates($leadLists, $user->id);
            $whatsapp = $this->verifyWhatsAppBatch($user, $waCandidates, $batchSize);
        }

        $handles = ['resolved' => 0, 'failed' => 0, 'skipped' => 0, 'remaining' => 0];
        if ($preview['handle_resolve']['can_resolve'] ?? false) {
            $handleCandidates = $this->handleResolveCandidates($leadLists, $user->id, $required);
            $handles = $this->resolveHandlesBatch($user, $handleCandidates, $batchSize);
        }

        $remainingAfter = $this->readiness->previewForLists($leadLists, $nodeModel, $user->id);
        $remainingTotal = (int) ($remainingAfter['contact_prep']['remaining_total'] ?? 0);

        $parts = [];
        if ($emailsQueued > 0) {
            $parts[] = "{$emailsQueued} email lookup".($emailsQueued === 1 ? '' : 's').' queued';
        }
        if ($phonesQueued > 0) {
            $parts[] = "{$phonesQueued} phone lookup".($phonesQueued === 1 ? '' : 's').' queued';
        }
        if ($whatsapp['verified'] > 0 || $whatsapp['failed'] > 0) {
            $parts[] = "{$whatsapp['verified']} WhatsApp verified, {$whatsapp['failed']} failed";
        }
        if ($handles['resolved'] > 0 || $handles['failed'] > 0) {
            $parts[] = "{$handles['resolved']} handle(s) resolved, {$handles['failed']} failed";
        }
        if (($handles['skipped'] ?? 0) > 0) {
            $parts[] = "{$handles['skipped']} skipped (connect that channel under Integrations)";
        }

        $message = $parts !== []
            ? 'Batch complete: '.implode(' · ', $parts).'.'
            : 'Nothing left to prepare in this batch.';

        if ($remainingTotal > 0) {
            $message .= " About {$remainingTotal} item(s) remaining — run another batch.";
        }

        return [
            'batch_size' => $batchSize,
            'emails_queued' => $emailsQueued,
            'phones_queued' => $phonesQueued,
            'whatsapp' => $whatsapp,
            'handles' => $handles,
            'remaining_total' => $remainingTotal,
            'message' => $message,
        ];
    }

    /**
     * Verify messaging channels for a single lead row (used by Leads page enrich).
     *
     * @param  array<string, mixed>  $row
     * @return array{whatsapp_verified: bool, handles_resolved: int, handles_failed: int, handles_skipped: int}
     */
    public function verifyContactsForRow(User $user, array $row): array
    {
        $result = [
            'whatsapp_verified' => false,
            'handles_resolved' => 0,
            'handles_failed' => 0,
            'handles_skipped' => 0,
        ];

        $phone = trim((string) ($row['phone'] ?? ''));
        if ($phone !== '' && trim((string) ($row['whatsapp_provider_id'] ?? '')) === '') {
            try {
                $candidate = [
                    'src' => (string) ($row['src'] ?? ''),
                    'list_hash' => (string) ($row['list_hash'] ?? ''),
                    'record_id' => (int) ($row['record_id'] ?? 0),
                    'phone' => $phone,
                    'linkedin_key' => (string) ($row['linkedin_key'] ?? ''),
                ];
                $wa = $this->contactService->verifyWhatsAppForUser($user, $phone);
                if ($wa['verified'] && $wa['provider_id']) {
                    $this->persistWhatsApp($candidate, $wa['provider_id'], $user->id, $candidate['linkedin_key']);
                    $result['whatsapp_verified'] = true;
                } else {
                    $this->markWhatsAppUnreachable($candidate);
                }
            } catch (\Throwable) {
                // Channel not connected or lookup failed — skip silently
            }
        }

        foreach (OutreachChannelRegistry::enabledSocialHandleChannels() as $channel) {
            $handle = trim((string) ($row["{$channel}_handle"] ?? ''));
            $existingId = trim((string) ($row["{$channel}_provider_id"] ?? ''));
            if ($existingId !== '') {
                continue;
            }

            // Instagram / X need a username. Telegram can also resolve from phone.
            $identifier = $handle;
            if ($identifier === '' && $channel === 'telegram' && $phone !== '') {
                $identifier = preg_replace('/\D+/', '', $phone) ?? '';
            }
            if ($identifier === '') {
                continue;
            }

            $candidate = [
                'channel' => $channel,
                'src' => (string) ($row['src'] ?? ''),
                'list_hash' => (string) ($row['list_hash'] ?? ''),
                'record_id' => (int) ($row['record_id'] ?? 0),
                'identifier' => $identifier,
                'linkedin_key' => (string) ($row['linkedin_key'] ?? ''),
            ];

            try {
                $providerId = $this->contactService->resolvePlatformIdentifier($user, $channel, $identifier);
            } catch (\Throwable) {
                $result['handles_skipped']++;

                continue;
            }

            if ($providerId) {
                $this->persistPlatformId($candidate, $providerId, $user->id);
                $result['handles_resolved']++;
            } else {
                $result['handles_failed']++;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     * @param  array<int, array<string, mixed>>  $nodeModel
     */
    private function queueEmailBatch(User $user, array $leadLists, array $nodeModel, int $batchSize): int
    {
        $limiter = app(EmailEnrichmentLimiter::class);
        $preview = $this->readiness->previewForLists($leadLists, $nodeModel, $user->id);

        if (! ($preview['email_fetch']['can_batch_fetch'] ?? false)) {
            return 0;
        }

        $batches = $preview['email_fetch']['batches'] ?? [];
        $fetchable = (int) ($preview['email_fetch']['fetchable'] ?? 0);
        if ($batches === [] || $fetchable <= 0) {
            return 0;
        }

        $capacity = $limiter->queueCapacity($user, min($fetchable, $batchSize));
        if (! ($capacity['allowed'] ?? false)) {
            return 0;
        }

        $left = min($batchSize, (int) ($capacity['max_queue_now'] ?? 0));
        $queued = 0;

        foreach ($batches as $batch) {
            if ($left <= 0) {
                break;
            }

            $src = (string) ($batch['list_src'] ?? 'aud');
            if ($src === 'sn') {
                $ids = array_values(array_map('intval', $batch['sn_lead_ids'] ?? []));
                $ids = array_slice($ids, 0, $left);
                if ($ids === []) {
                    continue;
                }
                \App\Models\SnLead::query()->whereIn('id', $ids)->update([
                    'email_fetch_attempted_at' => now(),
                    'email_fetch_status' => 'pending',
                ]);
                \App\Jobs\FetchSnEmailBatchJob::dispatchChunked($ids, $user->id, (string) ($batch['list_hash'] ?? ''));
                $queued += count($ids);
                $left -= count($ids);
                continue;
            }

            $ids = array_values(array_map('intval', $batch['audience_list_ids'] ?? []));
            $ids = array_slice($ids, 0, $left);
            if ($ids === []) {
                continue;
            }

            \App\Models\AudienceList::query()->whereIn('id', $ids)->update([
                'email_fetch_attempted_at' => now(),
                'email_fetch_status' => 'pending',
            ]);
            FetchAudienceEmailBatchJob::dispatchChunked($ids, $user->id);
            $queued += count($ids);
            $left -= count($ids);
        }

        return $queued;
    }

    /**
     * @param  array<int, array{list_hash: string, list_src: string}>  $leadLists
     */
    private function queuePhoneBatch(array $leadLists, int $userId, int $batchSize): int
    {
        $batches = $this->phoneFetchBatches($leadLists, $userId);
        $queued = 0;

        foreach ($batches as $batch) {
            if ($queued >= $batchSize) {
                break;
            }

            $remaining = $batchSize - $queued;
            $ids = array_slice($batch['record_ids'] ?? [], 0, $remaining);
            if ($ids === []) {
                continue;
            }

            if (($batch['list_src'] ?? 'aud') === 'aud') {
                FetchAudiencePhoneBatchJob::dispatch($ids, $userId);
            } else {
                FetchSnPhoneBatchJob::dispatch($ids, $userId, $batch['list_hash']);
            }

            $queued += count($ids);
        }

        return $queued;
    }

    private function paceMessagingLookup(): void
    {
        $min = (int) config('services.unipile_pacing.profile_lookup_delay_min_ms', 8000);
        $max = (int) config('services.unipile_pacing.profile_lookup_delay_max_ms', 20000);
        if ($max < $min) {
            $max = $min;
        }

        usleep(random_int($min, $max) * 1000);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyOverlayToSourceRows(int $userId, string $linkedinKey, array $payload): void
    {
        foreach (AudienceList::where('con_public_identifier', $linkedinKey)->orWhere('con_id', $linkedinKey)->get() as $row) {
            $updates = [];
            if (! empty($payload['email']) && empty($row->con_email)) {
                $updates['con_email'] = $payload['email'];
            }
            if (! empty($payload['phone']) && empty($row->con_phone)) {
                $updates['con_phone'] = $payload['phone'];
            }
            if ($updates !== []) {
                $row->update($updates);
            }
        }

        foreach (SnLead::where('lid', $linkedinKey)->orWhere('sn_lid', $linkedinKey)->get() as $row) {
            $updates = [];
            if (! empty($payload['email']) && empty($row->email)) {
                $updates['email'] = $payload['email'];
            }
            if (! empty($payload['phone']) && empty($row->phone)) {
                $updates['phone'] = $payload['phone'];
            }
            foreach (['instagram_handle', 'telegram_handle', 'twitter_handle'] as $field) {
                if (! empty($payload[$field]) && empty($row->{$field})) {
                    $updates[$field] = $payload[$field];
                }
            }
            if ($updates !== []) {
                $row->update($updates);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function persistWhatsApp(array $candidate, string $providerId, int $userId, string $linkedinKey): void
    {
        if ($linkedinKey !== '') {
            V2LeadContactOverlay::updateOrCreate(
                ['user_id' => $userId, 'linkedin_key' => $linkedinKey],
                ['whatsapp_provider_id' => $providerId],
            );
        }

        if (($candidate['src'] ?? '') === 'aud') {
            AudienceList::where('id', $candidate['record_id'])->update(['whatsapp_provider_id' => $providerId]);
        } elseif (($candidate['src'] ?? '') === 'csv') {
            V2OutreachImportLead::where('id', $candidate['record_id'])->update([
                'whatsapp_provider_id' => $providerId,
                'whatsapp_verify_status' => 'verified',
            ]);
        } else {
            SnLead::where('id', $candidate['record_id'])->update(['whatsapp_provider_id' => $providerId]);
        }
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function markWhatsAppUnreachable(array $candidate): void
    {
        if (($candidate['src'] ?? '') !== 'csv') {
            return;
        }

        V2OutreachImportLead::where('id', $candidate['record_id'])->update([
            'whatsapp_verify_status' => 'unreachable',
        ]);
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function persistPlatformId(array $candidate, string $providerId, int $userId): void
    {
        $channel = (string) ($candidate['channel'] ?? '');
        $field = "{$channel}_provider_id";
        $linkedinKey = (string) ($candidate['linkedin_key'] ?? '');

        if ($linkedinKey !== '') {
            V2LeadContactOverlay::updateOrCreate(
                ['user_id' => $userId, 'linkedin_key' => $linkedinKey],
                [$field => $providerId],
            );
        }

        if (($candidate['src'] ?? '') === 'sn') {
            SnLead::where('id', $candidate['record_id'])->update([$field => $providerId]);
        } elseif (($candidate['src'] ?? '') === 'csv') {
            V2OutreachImportLead::where('id', $candidate['record_id'])->update([$field => $providerId]);
        }
    }

    private function persistProviderIdForLeadSource(V2OutreachLead $lead, string $channel, string $providerId, int $userId): void
    {
        $field = "{$channel}_provider_id";
        $src = (string) ($lead->source_list_src ?? '');
        $recordId = (int) ($lead->source_record_id ?? 0);

        if ($src === 'csv' && $recordId > 0) {
            V2OutreachImportLead::query()->where('id', $recordId)->update([$field => $providerId]);
        }

        $linkedinKey = $this->resolver->normalizeLinkedinKey((string) ($lead->provider_profile_id ?? ''));
        if ($linkedinKey !== '') {
            V2LeadContactOverlay::updateOrCreate(
                ['user_id' => $userId, 'linkedin_key' => $linkedinKey],
                [$field => $providerId],
            );
        }
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, int>
     */
    private function mapCsvHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $index => $header) {
            $key = strtolower(trim(preg_replace('/[^a-z0-9_]+/i', '_', $header) ?? '', '_'));
            $map[$key] = $index;
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $cols
     * @param  array<string, int>  $headerMap
     * @return array<string, string>
     */
    private function parseCsvRow(array $cols, array $headerMap): array
    {
        $row = [];
        foreach ($headerMap as $key => $index) {
            $row[$key] = trim((string) ($cols[$index] ?? ''));
        }

        return $row;
    }

    private function cleanHandle(?string $value): ?string
    {
        $value = ltrim(trim((string) $value), '@');

        return $value !== '' ? $value : null;
    }
}
