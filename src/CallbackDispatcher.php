<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Closure;

final readonly class CallbackDispatcher implements TaskDispatcherInterface
{
    /** @var Closure(Occurrence): void */
    private Closure $callback;

    /** @param callable(Occurrence): void $callback */
    public function __construct(callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    public function dispatch(Occurrence $occurrence): void
    {
        ($this->callback)($occurrence);
    }
}
