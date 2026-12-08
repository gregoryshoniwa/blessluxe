<?php

namespace App\Services;

/** The customer's store credit doesn't cover what they asked for — the page offers a top-up. */
class NotEnoughCredit extends \RuntimeException
{
}
