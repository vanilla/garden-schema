<?php
/**
 * @copyright 2009-2026 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema\Tests\Fixtures;

use Garden\Schema\Schema;

/**
 * A schema that validates without compiled plans, because those are only used for `Schema` itself.
 */
class InterpretedSchema extends Schema {
}
