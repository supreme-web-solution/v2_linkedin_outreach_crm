<?php

namespace App\V2\Services;

use RuntimeException;

/** The calendar did not accept a meeting someone else was booking, so nothing was booked. */
class CalendarBookingFailed extends RuntimeException {}
