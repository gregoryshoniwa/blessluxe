<?php

namespace App\Services\Agents;

/** Instagram has the reel and is still preparing it: not a failure, just not yet. */
class StillProcessing extends \RuntimeException
{
}
