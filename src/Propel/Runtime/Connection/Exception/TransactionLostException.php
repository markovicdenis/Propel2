<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Connection\Exception;

/**
 * The connection wrapper no longer knows the driver's transaction: it ended behind the wrapper's back, or the driver could not say whether it is still open.
 *
 * The wrapper has reset its depth before throwing this. The work done in the lost transaction may or may not have been committed.
 */
class TransactionLostException extends ConnectionException
{
}
