<?php

namespace App\Filament\Auth;

use RuntimeException;

/** Thrown inside the admin sign-in when the (correctly identified) account is locked. */
class AccountLockedException extends RuntimeException {}
