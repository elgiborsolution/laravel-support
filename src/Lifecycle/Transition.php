<?php

namespace ElgiborSolution\Support\Lifecycle;

/** One declared transition of a Lifecycle (built by Lifecycle::transition() / fromArray()). */
final class Transition
{
    /**
     * @param  list<string>  $from  states the action may start from
     * @param  string  $permission  3-segment Module.Resource.Action, checked with the actor's can()
     */
    public function __construct(
        public readonly string $action,
        public readonly array $from,
        public readonly string $to,
        public readonly string $permission,
        public readonly bool $reasonRequired = false,
    ) {}

    public function allowsFrom(?string $state): bool
    {
        return $state !== null && in_array($state, $this->from, true);
    }
}
