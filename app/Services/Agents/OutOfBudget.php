<?php

namespace App\Services\Agents;

/** The month's cap is reached: the agents stop, they don't overspend and apologise. */
class OutOfBudget extends \RuntimeException
{
}
