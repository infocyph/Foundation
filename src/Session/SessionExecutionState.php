<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session;

/** Mutable browser-session state owned by one InterMix execution scope. */
final class SessionExecutionState
{
    /** @var list<BrowserSession> */
    public array $active = [];

    public ?SessionStoreInterface $store = null;

    /**
     * @throws \Throwable
     */
    public function __destruct()
    {
        $this->reset(false);
    }

    /**
     * @throws \Throwable
     */
    public function reset(bool $throw = true): void
    {
        $active = $this->active;
        $this->active = [];
        $this->store = null;
        $failure = null;

        for ($index = count($active) - 1; $index >= 0; --$index) {
            try {
                $active[$index]->release();
            } catch (\Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($throw && $failure !== null) {
            throw $failure;
        }
    }
}
