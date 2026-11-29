<?php

namespace App\Models\Concerns;

/**
 * The database keeps no time zone, and times are read back as the app's own. A time that
 * arrives in another zone is converted first, or it would move by the difference.
 */
trait StoresDatesInAppTimezone
{
    public function fromDateTime($value)
    {
        return empty($value) ? $value : $this->asDateTime($value)->copy()
            ->setTimezone((string) config('app.timezone', 'UTC'))
            ->format($this->getDateFormat());
    }
}
