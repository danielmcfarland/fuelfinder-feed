<?php

namespace App\FuelFinder;

/**
 * Fuel Finder locks credentials out for about 5 minutes after a failed login.
 */
class AuthLockoutException extends ApiException {}
