<?php

namespace App\V2\Voice;

use App\Models\VoiceSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Admin-managed AI Calling settings. Saved values override the env/config defaults at runtime,
 * so the rest of the code keeps reading config('ai_calling.*') as before.
 */
class AiCallingSettings
{
    private const CACHE_KEY = 'ai_calling.settings';

    /**
     * key => [config path, type, group, label, hint]
     *
     * @return array<string, array{path: string, type: string, group: string, label: string, hint: string}>
     */
    public static function definitions(): array
    {
        return [
            'unlimited' => ['path' => 'ai_calling.billing.unlimited', 'type' => 'bool', 'group' => 'plan', 'label' => 'Unlimited calling', 'hint' => 'Calls never wait for credits. Usage is still recorded. Individual workspaces can override this.'],
            'kill_switch' => ['path' => 'ai_calling.kill_switch', 'type' => 'bool', 'group' => 'plan', 'label' => 'Emergency stop (everyone)', 'hint' => 'Stops all AI calling for every workspace immediately.'],
            'shared_numbers' => ['path' => 'ai_calling.numbers.shared_mode', 'type' => 'bool', 'group' => 'numbers', 'label' => 'Everyone uses the shared numbers', 'hint' => 'Customers stop getting their own numbers and all calling uses the numbers you buy under Calling numbers.'],
            'shared_daily_calls' => ['path' => 'ai_calling.numbers.shared_daily_calls', 'type' => 'int', 'group' => 'numbers', 'label' => 'Calls per workspace per day (shared numbers)', 'hint' => 'The most calls one workspace can make in a day while everyone uses shared numbers. 0 = no limit. Individual workspaces can override this.'],
            'allow_number_purchase' => ['path' => 'ai_calling.numbers.allow_purchase', 'type' => 'bool', 'group' => 'numbers', 'label' => 'Customers can get new numbers', 'hint' => 'When off, they can only pick numbers that already exist. New numbers are billed monthly to your carrier account.'],
            'max_numbers' => ['path' => 'ai_calling.numbers.max_per_organization', 'type' => 'int', 'group' => 'numbers', 'label' => 'Numbers per workspace', 'hint' => 'The most numbers one workspace can have.'],
            'number_monthly_fee_credits' => ['path' => 'ai_calling.numbers.monthly_fee_credits', 'type' => 'float', 'group' => 'numbers', 'label' => 'Monthly fee per number (credits)', 'hint' => '0 = free. Charged when a number is added and every month after. Not charged in unlimited mode.'],
            'credit_value_cents' => ['path' => 'ai_calling.billing.credit_value_cents', 'type' => 'float', 'group' => 'pricing', 'label' => 'Value of 1 credit (cents)', 'hint' => 'What one credit is worth in provider cost.'],
            'markup' => ['path' => 'ai_calling.billing.markup', 'type' => 'float', 'group' => 'pricing', 'label' => 'Markup multiplier', 'hint' => '2 means customers are charged twice the real cost.'],
            'carrier_cents_per_minute' => ['path' => 'ai_calling.billing.estimated_carrier_cents_per_minute', 'type' => 'float', 'group' => 'pricing', 'label' => 'Carrier cost per minute (cents)', 'hint' => 'Estimate added to each call. Set it from your carrier invoice.'],
            'low_balance_credits' => ['path' => 'ai_calling.billing.low_balance_credits', 'type' => 'float', 'group' => 'pricing', 'label' => 'Low-balance warning (credits)', 'hint' => 'Customers get an alert when they drop below this.'],
            'org_max_concurrent' => ['path' => 'ai_calling.org_max_concurrent', 'type' => 'int', 'group' => 'capacity', 'label' => 'Simultaneous calls per workspace', 'hint' => 'Hard cap across all of a workspace\'s campaigns.'],
            'provider_max_concurrent' => ['path' => 'ai_calling.provider_max_concurrent', 'type' => 'int', 'group' => 'capacity', 'label' => 'Simultaneous calls overall', 'hint' => 'Hard cap across the whole platform. Keep it within your provider plan.'],
            'purchase_url' => ['path' => 'ai_calling.billing.purchase_url', 'type' => 'string', 'group' => 'links', 'label' => 'Buy-credits link', 'hint' => 'Where the "Buy credits" button goes. Empty = show a contact option.'],
            'support_email' => ['path' => 'ai_calling.billing.support_email', 'type' => 'string', 'group' => 'links', 'label' => 'Support email', 'hint' => 'Shown to customers who need credits or help.'],
        ];
    }

    /** @return array<string, mixed> Saved overrides only. */
    public function stored(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 60, fn () => Schema::hasTable('ai_calling_settings')
                ? DB::table('ai_calling_settings')->pluck('value', 'key')->map(fn ($v) => json_decode((string) $v, true))->all()
                : []);
        } catch (Throwable) {
            return [];
        }
    }

    /** Called on boot: saved values replace the env defaults. */
    public function applyToConfig(): void
    {
        $defs = self::definitions();
        foreach ($this->stored() as $key => $value) {
            if (isset($defs[$key]) && $value !== null) {
                config([$defs[$key]['path'] => $this->cast($defs[$key]['type'], $value)]);
            }
        }
    }

    /**
     * null or '' removes the override (back to the default).
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        $defs = self::definitions();
        foreach ($values as $key => $value) {
            if (! isset($defs[$key])) {
                continue;
            }
            if ($value === null || $value === '') {
                DB::table('ai_calling_settings')->where('key', $key)->delete();

                continue;
            }
            DB::table('ai_calling_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode($this->cast($defs[$key]['type'], $value)), 'updated_at' => now(), 'created_at' => now()],
            );
        }
        Cache::forget(self::CACHE_KEY);
        $this->applyToConfig();
    }

    /** Effective value of every setting, and whether it was changed from the default. @return list<array<string, mixed>> */
    public function describe(): array
    {
        $stored = $this->stored();
        $out = [];
        foreach (self::definitions() as $key => $d) {
            $out[] = $d + ['key' => $key, 'value' => config($d['path']), 'customised' => array_key_exists($key, $stored)];
        }

        return $out;
    }

    /** Settings for one workspace: its own override if set, otherwise the platform value. @return array{unlimited: bool, max_numbers: int, max_daily_calls: int} */
    public function forOrganization(?int $organizationId): array
    {
        $row = $organizationId ? VoiceSetting::query()->where('organization_id', $organizationId)->first(['unlimited', 'max_numbers', 'max_daily_calls']) : null;

        return [
            'unlimited' => $row?->unlimited !== null ? (bool) $row->unlimited : (bool) config('ai_calling.billing.unlimited'),
            'max_numbers' => $row?->max_numbers !== null ? (int) $row->max_numbers : (int) config('ai_calling.numbers.max_per_organization'),
            'max_daily_calls' => $row?->max_daily_calls !== null ? (int) $row->max_daily_calls : (int) config('ai_calling.numbers.shared_daily_calls'),
        ];
    }

    private function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => (int) $value,
            'float' => (float) $value,
            default => (string) $value,
        };
    }
}
