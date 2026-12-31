<?php

namespace Jiannei\LaravelHttp\Client\Promises;

use GuzzleHttp\Promise\PromiseInterface;

// PHP 7.2 added parameter widening. These signatures then satisfy Promises
// 1.x as well as the typed interface in 2.x and 3.x, without implicit nullables.
if (PHP_VERSION_ID < 70200) {
    /** @internal */
    abstract class PromiseAdapter extends LegacyPromiseAdapter implements PromiseInterface {}
} else {
    /** @internal */
    abstract class PromiseAdapter implements PromiseInterface
    {
        abstract protected function forward($method, array $parameters);

        public function then($onFulfilled = null, $onRejected = null): PromiseInterface
        {
            return $this->forward('then', [$onFulfilled, $onRejected]);
        }

        public function resolve($value = null): void
        {
            $this->forward('resolve', [$value]);
        }

        public function reject($reason): void
        {
            $this->forward('reject', [$reason]);
        }

        public function cancel(): void
        {
            $this->forward('cancel', []);
        }
    }
}
