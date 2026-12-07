<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Recover only from a confirmed, side-effect-free commit capacity rejection. */
enum CapacityRecoveryPolicy
{
    case Block;
    case ReduceBatch;
}
