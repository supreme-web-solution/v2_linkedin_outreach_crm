<?php

namespace App\V2\Voice;

use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\V2LeadContactOverlay;
use App\Models\V2OutreachImportLead;
use App\V2\Outreach\OutreachLeadContactResolver;
use App\V2\Services\LeadListService;
use Generator;

/**
 * People with phone numbers in the lead lists this app collected (LinkedIn,
 * Sales Navigator, Instagram and spreadsheet imports). Only the user's own lists
 * are ever read. Having a number is not consent: that is recorded separately.
 */
class VoiceLeadSource
{
    public const MAX_PER_ADD = 5000;

    public function __construct(
        private readonly LeadListService $leadLists,
        private readonly OutreachLeadContactResolver $resolver,
        private readonly VoiceContactImporter $importer,
    ) {}

    /**
     * Every list with how many people can be called. Lists with someone to call come first.
     *
     * @return list<array{list_id: string, src: string, name: string, source: string, total: int, ready: int, no_code: int}>
     */
    public function lists(int $userId): array
    {
        $lists = $this->ownLists($userId);
        $overlay = $this->overlayPhones($userId);

        $counts = [];
        foreach (collect($lists)->groupBy('src') as $src => $group) {
            foreach ($this->people($group->all(), (string) $src, $overlay) as $person) {
                $key = $src.':'.$person['list_id'];
                $counts[$key] ??= ['ready' => 0, 'no_code' => 0];
                $counts[$key][$person['phone'] ? 'ready' : 'no_code']++;
            }
        }

        return collect($lists)
            ->map(fn (array $list) => [
                'list_id' => $list['list_id'],
                'src' => $list['src'],
                'name' => $list['list_name'],
                'source' => $list['source'],
                'total' => $list['total_leads'],
            ] + ($counts[$list['src'].':'.$list['list_id']] ?? ['ready' => 0, 'no_code' => 0]))
            ->sortByDesc(fn (array $list) => $list['ready'] > 0)
            ->values()
            ->all();
    }

    /**
     * The people in one list who have a number, for picking them one by one.
     *
     * @return array{people: list<array{id: int, name: ?string, company: ?string, job_title: ?string, number: string, ready: bool}>, more: bool}
     */
    public function listPeople(int $userId, string $listId, string $src, int $limit = 1000): array
    {
        $list = $this->ownList($this->ownLists($userId), $listId, $src);
        abort_unless($list !== null, 404);

        $people = [];
        foreach ($this->people([$list], $src, $this->overlayPhones($userId)) as $person) {
            if (count($people) === $limit) {
                return ['people' => $people, 'more' => true];
            }
            $people[] = [
                'id' => $person['id'],
                'name' => $person['name'],
                'company' => $person['company'],
                'job_title' => $person['job_title'],
                'number' => $person['phone'] ?? $person['number'],
                'ready' => $person['phone'] !== null,
            ];
        }

        return ['people' => $people, 'more' => false];
    }

    /**
     * Turn a choice of whole lists and single people into rows ready to import,
     * one per phone number. Stops just past MAX_PER_ADD so the caller can refuse.
     *
     * @param  list<array{list_id: string, src: string, select_all?: bool, lead_ids?: list<int>}>  $choices
     * @return array{rows: list<array{name: ?string, phone: string, company: ?string, job_title: ?string}>, no_code: int}
     */
    public function selected(int $userId, array $choices): array
    {
        $lists = $this->ownLists($userId);
        $overlay = $this->overlayPhones($userId);
        $rows = [];
        $noCode = [];

        foreach ($choices as $choice) {
            $src = (string) $choice['src'];
            $list = $this->ownList($lists, (string) $choice['list_id'], $src);
            abort_unless($list !== null, 404);

            $all = (bool) ($choice['select_all'] ?? false);
            $ids = array_map('intval', $choice['lead_ids'] ?? []);
            if (! $all && $ids === []) {
                continue;
            }

            foreach ($this->people([$list], $src, $overlay, $all ? [] : $ids) as $person) {
                if ($person['phone'] === null) {
                    $noCode[$src.':'.$person['id']] = true;

                    continue;
                }

                $rows[$person['phone']] ??= [
                    'name' => $person['name'],
                    'phone' => $person['phone'],
                    'company' => $person['company'],
                    'job_title' => $person['job_title'],
                ];

                if (count($rows) > self::MAX_PER_ADD) {
                    break 2;
                }
            }
        }

        return ['rows' => array_values($rows), 'no_code' => count($noCode)];
    }

    /** @return list<array<string, mixed>> */
    private function ownLists(int $userId): array
    {
        return $this->leadLists->listsForUser($userId)->where('list_id', '!=', '')->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lists
     * @return array<string, mixed>|null
     */
    private function ownList(array $lists, string $listId, string $src): ?array
    {
        return collect($lists)->first(fn (array $l) => $l['src'] === $src && $l['list_id'] === $listId);
    }

    /**
     * Numbers found later (enrichment), kept apart from the list rows.
     *
     * @return array<string, string> LinkedIn key => number
     */
    private function overlayPhones(int $userId): array
    {
        return V2LeadContactOverlay::query()
            ->where('user_id', $userId)
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get(['linkedin_key', 'phone'])
            ->mapWithKeys(fn (V2LeadContactOverlay $row) => [strtolower((string) $row->linkedin_key) => trim((string) $row->phone)])
            ->all();
    }

    /**
     * Everyone in these lists (all from one source) who has some phone number.
     * "phone" is null when the number has no country code, as we never guess one.
     *
     * @param  list<array<string, mixed>>  $lists
     * @param  array<string, string>  $overlay
     * @param  list<int>  $ids  limit to these people
     * @return Generator<int, array{list_id: string, id: int, name: ?string, company: ?string, job_title: ?string, number: string, phone: ?string}>
     */
    private function people(array $lists, string $src, array $overlay, array $ids = []): Generator
    {
        $listIds = array_column($lists, 'list_id');

        $query = match ($src) {
            'aud' => AudienceList::query()->whereIn('audience_id', $listIds)
                ->select(['id', 'audience_id', 'con_first_name', 'con_last_name', 'con_company_name', 'con_job_title', 'con_phone', 'con_public_identifier', 'con_id']),
            'sn' => SnLead::query()->whereIn('sn_list_id', $listIds)->with('company')
                ->select(['id', 'sn_list_id', 'first_name', 'last_name', 'headline', 'phone', 'lid', 'sn_lid']),
            default => V2OutreachImportLead::query()->whereIn('import_list_id', array_column($lists, 'id'))
                ->select(['id', 'import_list_id', 'full_name', 'phone']),
        };

        $phoneColumn = $src === 'aud' ? 'con_phone' : 'phone';
        // Only LinkedIn people can have a number stored apart from their row.
        if ($src === 'csv' || $overlay === []) {
            $query->whereNotNull($phoneColumn)->where($phoneColumn, '!=', '');
        }
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        $importHashes = array_column($lists, 'list_id', 'id');

        foreach ($query->lazyById(1000) as $row) {
            $number = trim((string) $row->{$phoneColumn});
            if ($number === '' && $src !== 'csv') {
                $profile = $src === 'aud' ? ($row->con_public_identifier ?: $row->con_id) : ($row->lid ?: $row->sn_lid);
                $number = $overlay[$this->resolver->normalizeLinkedinKey((string) $profile)] ?? '';
            }
            if ($number === '') {
                continue;
            }

            [$listId, $name, $company, $title] = match ($src) {
                'aud' => [$row->audience_id, $row->con_first_name.' '.$row->con_last_name, $row->con_company_name, $row->con_job_title],
                'sn' => [$row->sn_list_id, $row->first_name.' '.$row->last_name, $row->company?->company_name, $row->headline],
                default => [$importHashes[$row->import_list_id] ?? '', $row->full_name, null, null],
            };

            yield [
                'list_id' => (string) $listId,
                'id' => (int) $row->id,
                'name' => $this->text($name),
                'company' => $this->text($company),
                'job_title' => $this->text($title),
                'number' => $number,
                'phone' => $this->importer->normalizePhone($number),
            ];
        }
    }

    private function text(mixed $value): ?string
    {
        $value = mb_substr(trim((string) $value), 0, 191);

        return $value !== '' ? $value : null;
    }
}
