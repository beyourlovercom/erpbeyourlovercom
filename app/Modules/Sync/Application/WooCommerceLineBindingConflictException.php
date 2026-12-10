<?php

namespace App\Modules\Sync\Application;

/** A pre-write, optional product association problem, not a package conflict. */
final class WooCommerceLineBindingConflictException extends WooCommerceTrackingConflictException {}
