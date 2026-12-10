<?php

namespace WcfaTests\Cases;

/**
 * Raised in place of wp_die() so AJAX handlers can be exercised in-process.
 *
 * Lives in its own file because more than one case needs it: the runner loads
 * only the cases matching the filter, and a class declared inside one case is
 * missing for the others.
 *
 * @package WcfaTests
 */
class WpdfExitSignal extends \Exception {
}
