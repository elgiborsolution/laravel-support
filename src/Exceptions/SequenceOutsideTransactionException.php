<?php

namespace ElgiborSolution\Support\Exceptions;

use LogicException;

/** Sequence::next() was called outside a transaction on its connection (the number could not be gapless). */
class SequenceOutsideTransactionException extends LogicException
{
}
