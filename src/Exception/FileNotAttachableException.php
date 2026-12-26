<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageAttachments\Exception;

use InvalidArgumentException;
use Rasuvaeff\Yii3Filestorage\Exception\FilestorageException;

/**
 * The file cannot be attached: it is not a file the current scope can see.
 *
 * One exception for both ways of finding that out. The file was not there —
 * or belonged to another tenant, or was handed over under another spelling of
 * its id — when `attach()` or `sync()` looked it up. Or it was there, and was
 * removed before the link was inserted: the foreign key then refuses the link,
 * and the driver's exception is the previous one.
 *
 * An `InvalidArgumentException`, which is what the look-up used to throw, so a
 * caller that caught that still does. A bad owner type, owner id or role stays
 * a plain `InvalidArgumentException`.
 *
 * @api
 */
final class FileNotAttachableException extends InvalidArgumentException implements FilestorageException {}
