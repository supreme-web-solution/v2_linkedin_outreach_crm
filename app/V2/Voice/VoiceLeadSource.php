<?php

namespace App\V2\Voice;

use App\Models\AudienceList;
use App\Models\SnLead;
use App\Models\V2LeadContactOverlay;
use App\Models\V2OutreachImportLead;
use App\V2\Outreach\OutreachLeadContactResolver;
use App\V2\Services\LeadListService;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * People with phone numbers in the lead lists this app collected (LinkedIn,
 * Sales Navigator, Instagram and spreadsheet imports). Only the user's own lists
 * are ever read.
 */
class VoiceLeadSource
{
    public const MAX_PER_ADD = 5000;

    public const LISTS_PER_PAGE = 20;

    public const PEOPLE_PER_PAGE = 50;

    public function __construct(
        private readonly LeadListService $leadLists,
        private readonly OutreachLeadContactResolver $resolver,
        private readonly VoiceContactImporter $importer,
    ) {}

    /**
     * A page of lists with how many people in each can be called. Lists holding numbers
     * come first, and people are only counted for the lists on the page asked for.
     *
     * @return array{lists: list<array{list_id: string, src: string, name: string, source: string, total: int, ready: int, no_code: int}>, more: bool}
     */
    public function lists(int $userId, string $search = '', int $page = 1): array
    {
        $search = trim($search);
        $matching = collect($this->ownLists($userId))
            ->filter(fn (array $l) => $search === '' || mb_stripos($l['list_name'].' '.$l['source'], $search) !== false);
        $overlay = $this->overlayPhones($userId);
        $withNumbers = $this->listsWithNumbers($matching->all(), $overlay);

        $lists = $matching
            ->sortByDesc(fn (array $l) => isset($withNumbers[$l['src'].':'.$l['list_id']]))
            ->forPage($page, self::LISTS_PER_PAGE)
            ->values()
            ->all();

        $counts = [];
        foreach (collect($lists)->groupBy('src') as $src => $group) {
            foreach ($this->people($group->all(), (string) $src, $overlay) as $person) {
                $key = $src.':'.$person['list_id'];
                $counts[$key] ??= ['ready' => 0, 'no_code' => 0];
                $counts[$key][$person['phone'] ? 'ready' : 'no_code']++;
            }
        }

        $shown = collect($lists)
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

        return ['lists' => $shown, 'more' => $matching->count() > $page * self::LISTS_PER_PAGE];
    }

    /**
     * One page of the people in a list who have a number, for picking them one by one.
     *
     * @param  int  $after  the "next" value of the page before
     * @return array{people: list<array{id: int, name: ?string, company: ?string, job_title: ?string, number: string, ready: bool}>, next: ?int}
     */
    public function listPeople(int $userId, string $listId, string $src, string $search = '', int $after = 0): array
    {
        $list = $this->ownList($this->ownLists($userId), $listId, $src);
        abort_unless($list !== null, 404);

        $people = [];
        foreach ($this->people([$list], $src, $this->overlayPhones($userId), [], $search, $after) as $person) {
            if (count($people) === self::PEOPLE_PER_PAGE) {
                return ['people' => $people, 'next' => $people[self::PEOPLE_PER_PAGE - 1]['id']];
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

        return ['people' => $people, 'next' => null];
    }

    /**
     * Turn a choice of whole lists and single people into rows ready to import,
     * one per phone number. Stops just past MAX_PER_ADD so the caller can refuse.
     *
     * @param  list<array{list_id: string, src: string, select_all?: bool, lead_ids?: list<int>, excluded_ids?: list<int>}>  $choices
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
            // People unticked from a whole list.
            $excluded = $all ? array_flip(array_map('intval', $choice['excluded_ids'] ?? [])) : [];

            foreach ($this->people([$list], $src, $overlay, $all ? [] : $ids) as $person) {
                if (isset($excluded[$person['id']])) {
                    continue;
                }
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

    /**
     * People in any of the user's lists matching a name or company, one per phone number.
     *
     * @return list<array{name: ?string, phone: string, company: ?string, job_title: ?string}>
     */
    public function find(int $userId, string $search, int $limit = 6): array
    {
        $overlay = $this->overlayPhones($userId);
        $found = [];

        foreach (collect($this->ownLists($userId))->groupBy('src') as $src => $group) {
            foreach ($this->people($group->all(), (string) $src, $overlay, [], $search) as $person) {
                if ($person['phone'] === null) {
                    continue;
                }
                $found[$person['phone']] ??= [
                    'name' => $person['name'],
                    'phone' => $person['phone'],
                    'company' => $person['company'],
                    'job_title' => $person['job_title'],
                ];
                if (count($found) === $limit) {
                    break 2;
                }
            }
        }

        return array_values($found);
    }

    /**
     * People with a callable number that is not among the given ones.
     *
     * @param  array<string, true>  $taken  numbers to leave out
     * @return list<array{name: ?string, phone: string, company: ?string, job_title: ?string}>
     */
    public function uncalled(int $userId, array $taken, int $limit): array
    {
        $overlay = $this->overlayPhones($userId);
        $rows = [];

        foreach (collect($this->ownLists($userId))->groupBy('src') as $src => $group) {
            foreach ($this->people($group->all(), (string) $src, $overlay) as $person) {
                $phone = $person['phone'];
                if ($phone === null || isset($taken[$phone])) {
                    continue;
                }
                $rows[$phone] ??= ['name' => $person['name'], 'phone' => $phone, 'company' => $person['company'], 'job_title' => $person['job_title']];
                if (count($rows) >= $limit) {
                    break 2;
                }
            }
        }

        return array_values($rows);
    }

    /** Every list of the user's, whole, for selected(). */
    public function everything(int $userId): array
    {
        return array_map(fn (array $l) => ['list_id' => $l['list_id'], 'src' => $l['src'], 'select_all' => true], $this->ownLists($userId));
    }

    /**
     * Totals across all of the user's lists: how many people can be called now, how many
     * have a number without a country code, and how many have no number yet.
     *
     * @return array{total: int, ready: int, no_code: int, without_number: int}
     */
    public function summary(int $userId): array
    {
        $lists = $this->ownLists($userId);
        $overlay = $this->overlayPhones($userId);

        $total = (int) collect($lists)->sum(fn (array $l) => (int) ($l['total_leads'] ?? 0));
        $ready = 0;
        $noCode = 0;

        foreach (collect($lists)->groupBy('src') as $src => $group) {
            foreach ($this->people($group->all(), (string) $src, $overlay) as $person) {
                $person['phone'] ? $ready++ : $noCode++;
            }
        }

        return [
            'total' => $total,
            'ready' => $ready,
            'no_code' => $noCode,
            'without_number' => max(0, $total - $ready - $noCode),
        ];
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
     * Which of these lists hold a number at all, found without reading everyone in them.
     *
     * @param  list<array<string, mixed>>  $lists
     * @param  array<string, string>  $overlay
     * @return array<string, true> "src:list_id" => true
     */
    private function listsWithNumbers(array $lists, array $overlay): array
    {
        $found = [];
        foreach (collect($lists)->groupBy('src') as $src => $group) {
            [$query, $listColumn, $phoneColumn, $profileColumns] = match ($src) {
                'aud' => [AudienceList::query(), 'audience_id', 'con_phone', ['con_public_identifier', 'con_id']],
                'sn' => [SnLead::query(), 'sn_list_id', 'phone', ['lid', 'sn_lid']],
                default => [V2OutreachImportLead::query(), 'import_list_id', 'phone', []],
            };
            // Spreadsheet rows point at a list by its row id, the others by the list's own id.
            $listIds = $group->pluck('list_id', $src === 'csv' ? 'id' : 'list_id')->all();

            $query->whereIn($listColumn, array_keys($listIds))->where(function ($q) use ($phoneColumn, $profileColumns, $overlay) {
                $q->where(fn ($filled) => $filled->whereNotNull($phoneColumn)->where($phoneColumn, '!=', ''));
                foreach ($profileColumns as $column) {
                    foreach (array_chunk(array_map('strval', array_keys($overlay)), 1000) as $keys) {
                        $q->orWhereIn(DB::raw("LOWER({$column})"), $keys);
                    }
                }
            });

            foreach ($query->distinct()->pluck($listColumn) as $id) {
                $found[$src.':'.$listIds[$id]] = true;
            }
        }

        return $found;
    }

    /**
     * Everyone in these lists (all from one source) who has some phone number.
     * "phone" is null when the number has no country code, as we never guess one.
     *
     * @param  list<array<string, mixed>>  $lists
     * @param  array<string, string>  $overlay
     * @param  list<int>  $ids  limit to these people
     * @param  string  $search  every word must appear in the name, company, job title or number
     * @param  int  $after  only people after this one, in the order they are read
     * @return Generator<int, array{list_id: string, id: int, name: ?string, company: ?string, job_title: ?string, number: string, phone: ?string}>
     */
    private function people(array $lists, string $src, array $overlay, array $ids = [], string $search = '', int $after = 0): Generator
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
        if ($after > 0) {
            $query->where('id', '>', $after);
        }

        $searched = match ($src) {
            'aud' => ['con_first_name', 'con_last_name', 'con_company_name', 'con_job_title', 'con_phone'],
            'sn' => ['first_name', 'last_name', 'headline', 'phone'],
            default => ['full_name', 'phone'],
        };
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $query->where(function ($q) use ($searched, $src, $word) {
                foreach ($searched as $column) {
                    $q->orWhere($column, 'like', "%{$word}%");
                }
                if ($src === 'sn') {
                    $q->orWhereHas('company', fn ($company) => $company->where('company_name', 'like', "%{$word}%"));
                }
            });
        }

        $importHashes = array_column($lists, 'list_id', 'id');

        foreach ($query->lazyById(500) as $row) {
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
