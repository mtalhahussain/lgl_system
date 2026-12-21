<?php

namespace App\Exceptions;

use RuntimeException;

/** Raised when Admin tries to create branch-owned data while viewing All branches. */
class BranchSelectionRequired extends RuntimeException
{
    public const MESSAGE = 'You are viewing all branches. Select a branch in the top bar before adding records.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
