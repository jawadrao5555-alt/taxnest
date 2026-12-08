<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/** A paid queued receipt must stay visible until its customer identity is reconciled. */
final class PosQueuedContactReconciliation extends ValidationException
{
}
