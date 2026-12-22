<?php

namespace App\Exceptions;

use RuntimeException;

/** An Apple ID token we will not accept. The message says why, for the log only. */
class InvalidAppleIdToken extends RuntimeException {}
