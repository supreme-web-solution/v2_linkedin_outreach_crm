<?php

namespace App\V2\Voice;

/**
 * The carrier will not sell a second number so soon after the last one unless
 * someone says they meant it. Nothing has been bought when this is thrown.
 */
class RecentPurchaseException extends NumberSetupException {}
