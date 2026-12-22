<?php

namespace App\Exceptions;

use RuntimeException;

/** Data that Apple's App Store did not sign, or not for us. The message says why, for the log only. */
class InvalidAppStoreData extends RuntimeException {}
