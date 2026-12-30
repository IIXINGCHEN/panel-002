<?php

namespace App\Support\Push;

use RuntimeException;

/** Apple's push service can't take an alert just now: try again in a while. */
final class ApnsBusy extends RuntimeException {}
